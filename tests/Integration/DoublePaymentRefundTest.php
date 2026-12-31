<?php

declare(strict_types=1);

/*************************************************************************************/
/*      This file is part of the Thelia package.                                     */
/*                                                                                   */
/*      Copyright (c) OpenStudio                                                     */
/*      email : dev@thelia.net                                                       */
/*      web : http://www.thelia.net                                                  */
/*                                                                                   */
/*      For the full copyright and license information, please view the LICENSE.txt  */
/*      file that was distributed with this source code.                             */
/*************************************************************************************/

namespace PayzenEmbedded\Tests\Integration;

use PayzenEmbedded\LyraClient\RefundOutcome;
use PayzenEmbedded\PayzenEmbedded;
use Symfony\Component\Lock\LockFactory;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Enum\RefundReason;
use Thelia\Domain\Payment\Exception\PaymentRefusedException;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Domain\Payment\Service\PaymentTransactionTotalsReader;
use Thelia\Model\Order;

/**
 * An order paid twice at PayZen: giving one of the two payments back, from wherever, leaves it paid
 * for, and giving both back refunds it.
 */
final class DoublePaymentRefundTest extends RefundIntegrationTestCase
{
    private const CREDIT = 'ffff0000000000000000000000000001';

    private const OTHER_CREDIT = 'ffff0000000000000000000000000002';

    public function testThePaymentGivenBackFromThePayZenBackOfficeLeavesTheOrderPaid(): void
    {
        foreach (['first', 'second'] as $givenBack) {
            [$order, $first, $second] = $this->orderPaidTwice();
            $credit = $this->credit($order, 'first' === $givenBack ? $first : $second, bin2hex(random_bytes(16)), 10000);

            $this->wrapper()->processPaymentResponse($this->notificationOf($order, $credit));
            $this->assertStillPaidFor($order);

            $this->platform->listed[] = $credit;
            $this->refresh($order);
            $this->assertStillPaidFor($order);

            $other = $this->credit($order, 'first' === $givenBack ? $second : $first, bin2hex(random_bytes(16)), 10000);
            $this->wrapper()->processPaymentResponse($this->notificationOf($order, $other));

            self::assertTrue($this->reread($order)->isRefunded(), 'Both payments were given back.');
            $refunds = $this->journal($order, PaymentTransactionType::REFUND);
            self::assertCount(1, $refunds);
            self::assertSame($other['uuid'], $refunds[0]->getPspReference());
        }
    }

    public function testThePaymentGivenBackLearntByARefreshOnlyLeavesTheOrderPaid(): void
    {
        [$order, , $second] = $this->orderPaidTwice();
        $this->platform->listed[] = $this->credit($order, $second, self::CREDIT, 10000);

        $this->refresh($order);

        $this->assertStillPaidFor($order);
    }

    public function testThePaymentGivenBackFromTheFormOfTheModuleLeavesTheOrderPaid(): void
    {
        [$order, , $second] = $this->orderPaidTwice();
        $credit = $this->credit($order, $second, self::CREDIT, 10000);
        // The platform does not promise to repeat which payment it gives back.
        unset($credit['transactionDetails']);
        $this->platform->refundAnswer = ['status' => 'SUCCESS', 'answer' => $credit];

        self::assertSame(RefundOutcome::PartiallyRefunded, $this->platform->refundTransaction($order, 10000));

        $this->assertStillPaidFor($order);
    }

    public function testThePaymentGivenBackFromTheliaIsRefusedBeforeItMarksTheOrderRefunded(): void
    {
        [$order, , $second] = $this->orderPaidTwice();
        $this->platform->refundAnswer = ['status' => 'SUCCESS', 'answer' => $this->credit($order, $second, self::CREDIT, 10000)];

        try {
            $this->getService(PaymentRefundService::class)->refund($order, 100.0, RefundReason::Other);
            self::fail('Thelia knows one payment of the two: giving it back would mark the order refunded.');
        } catch (PaymentRefusedException $refused) {
            self::assertStringContainsString('twice', $refused->getMessage());
        }

        self::assertSame([], $this->platform->refundRequests(), 'Nothing was sent.');
        self::assertTrue($this->reread($order)->isPaid(false));
        self::assertSame('100.000000', $this->refundable($order));
    }

    public function testAPartOfThePaymentIsStillGivenBackFromThelia(): void
    {
        [$order, , $second] = $this->orderPaidTwice();
        $this->platform->refundAnswer = ['status' => 'SUCCESS', 'answer' => $this->credit($order, $second, self::OTHER_CREDIT, 3000)];

        self::assertTrue($this->getService(PaymentRefundService::class)->refund($order, 30.0, RefundReason::Other)->isSucceeded());

        self::assertSame('70.000000', $this->refundable($order));
        self::assertTrue($this->reread($order)->isPaid(false));

        $this->platform->refundAnswer = ['status' => 'SUCCESS', 'answer' => $this->credit($order, $second, self::CREDIT, 7000)];
        $this->expectException(PaymentRefusedException::class);
        $this->getService(PaymentRefundService::class)->refund($order, 70.0, RefundReason::Other);
    }

    public function testCancellingTheSecondPaymentBeforeItsRemittanceLeavesTheOrderPaid(): void
    {
        [$order, , $second] = $this->orderPaidTwice('AUTHORISED');
        $this->platform->refundAnswer = ['status' => 'SUCCESS', 'answer' => [
            'uuid' => $second,
            'status' => 'UNPAID',
            'detailedStatus' => 'CANCELLED',
            'operationType' => 'DEBIT',
            'amount' => 10000,
            'currency' => 'EUR',
            'creationDate' => '2026-10-19T10:05:00+00:00',
        ]];

        self::assertSame(RefundOutcome::Cancelled, $this->platform->refundTransaction($order, 10000));

        $this->assertStillPaidFor($order);
    }

    /**
     * @return array{Order, string, string} the order, and the uuids of its two debits, the one it stands on last
     */
    private function orderPaidTwice(string $detailedStatus = 'CAPTURED'): array
    {
        [$order, $first] = $this->paidOrder($detailedStatus);
        $second = bin2hex(random_bytes(16));
        $notification = $this->notificationOfAPaymentOf($order, 10000, ['uuid' => $second, 'detailedStatus' => $detailedStatus, 'creationDate' => '2026-10-19T10:05:00+00:00']);
        $this->wrapper()->processPaymentResponse($notification);
        $this->platform->listed[] = $notification['transactions'][0] + ['orderDetails' => ['orderId' => $order->getRef(), 'mode' => PayzenEmbedded::platformMode()]];

        $order = $this->reread($order);
        self::assertSame($second, $order->getTransactionRef());
        self::assertCount(1, $this->journal($order, PaymentTransactionType::CAPTURE), 'The journal holds one payment.');

        return [$order, $first, $second];
    }

    private function assertStillPaidFor(Order $order): void
    {
        self::assertTrue($this->reread($order)->isPaid(false), 'PayZen still holds the other payment.');
        self::assertSame([], $this->journal($order, PaymentTransactionType::REFUND));
        self::assertSame('100.000000', $this->refundable($order));
    }

    private function refresh(Order $order): void
    {
        $client = new RecordingGetClient($this->dispatcher(), $this->getService(LockFactory::class), null);
        $client->listed = $this->platform->listed;
        $client->getTransaction($this->reread($order));
    }

    private function refundable(Order $order): string
    {
        return $this->getService(PaymentTransactionTotalsReader::class)->forOrder((int) $order->getId())->refundable();
    }
}
