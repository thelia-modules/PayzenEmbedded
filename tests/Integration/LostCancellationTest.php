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

use Lyra\Exceptions\LyraException;
use PayzenEmbedded\PayzenEmbedded;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Lock\LockFactory;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Enum\RefundReason;
use Thelia\Domain\Payment\Exception\PaymentProviderUnreachableException;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Model\Order;

/**
 * Thelia gave back a payment not remitted yet, and the answer was lost: PayZen cancelled the payment
 * itself, with no refund transaction to notify. The line Thelia wrote is settled by that cancellation.
 */
final class LostCancellationTest extends RefundIntegrationTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function reports(): iterable
    {
        foreach (['PAID', 'RUNNING'] as $statusBefore) {
            foreach (['notification', 'refresh'] as $source) {
                yield $statusBefore.', '.$source => [$statusBefore, $source];
            }
        }
    }

    #[DataProvider('reports')]
    public function testTheCancellationSettlesTheLineTheliaWrote(string $statusBefore, string $source): void
    {
        [$order, $cancelled] = $this->cancelledWithoutAnAnswer($statusBefore, 100.0);

        $this->report($order, $cancelled, $source);
        $this->report($order, $cancelled, $source);

        $refunds = $this->journal($order, PaymentTransactionType::REFUND);
        self::assertCount(1, $refunds);
        self::assertTrue($refunds[0]->isSucceeded(), 'The money was let go: nothing is left waiting.');
        self::assertSame($cancelled['uuid'], $refunds[0]->getPspReference());
        self::assertFalse($this->reread($order)->isPaid(false));
    }

    public function testACancellationTheliaDidNotAskWritesNoRefund(): void
    {
        [$order, $debit] = $this->paidOrder('AUTHORISED');

        $this->report($order, $this->cancellation($order, $debit), 'notification');

        self::assertSame([], $this->journal($order, PaymentTransactionType::REFUND));
    }

    public function testTheNotificationThatOvertakesTheAnswerLeavesTheOrderCancelled(): void
    {
        [$order, $debit] = $this->paidOrder('AUTHORISED');
        $cancelled = $this->cancellation($order, $debit);
        $this->platform->meanwhile = function () use ($order, $cancelled): void {
            $this->report($order, $cancelled, 'notification');
            self::assertTrue($this->reread($order)->isPaid(false), 'The answer moves the order, not refunded in between.');
        };
        $this->platform->refundAnswer = ['status' => 'SUCCESS', 'answer' => $cancelled];

        $line = $this->getService(PaymentRefundService::class)->refund($order, 100.0, RefundReason::Cancellation);

        self::assertTrue($line->isSucceeded());
        self::assertCount(1, $this->journal($order, PaymentTransactionType::REFUND));
        self::assertTrue($this->reread($order)->isCancelled(), 'Cancelled, as when the answer comes first.');
    }

    /**
     * @return array{Order, array<string, mixed>}
     */
    private function cancelledWithoutAnAnswer(string $statusBefore, float $amount): array
    {
        $order = $this->orderWorth('100.000000', $this->customer());
        $debit = bin2hex(random_bytes(16));
        $payment = $this->notificationOfAPaymentOf($order, 10000, ['uuid' => $debit, 'status' => $statusBefore, 'detailedStatus' => 'PAID' === $statusBefore ? 'AUTHORISED' : 'WAITING_AUTHORISATION']);
        $this->wrapper()->processPaymentResponse($payment);
        self::assertTrue($this->reread($order)->isPaid(false));
        $this->platform->listed = [$payment['transactions'][0] + ['orderDetails' => $payment['orderDetails']]];
        $this->platform->refundAnswer = new LyraException('Connection reset');

        try {
            $this->getService(PaymentRefundService::class)->refund($this->reread($order), $amount, RefundReason::Cancellation);
            self::fail('The outcome is unknown.');
        } catch (PaymentProviderUnreachableException) {
        }

        return [$order, $this->cancellation($order, $debit)];
    }

    /**
     * @return array<string, mixed>
     */
    private function cancellation(Order $order, string $debit): array
    {
        return $this->notificationOfAPaymentOf($order, 10000, ['uuid' => $debit, 'status' => 'UNPAID', 'detailedStatus' => 'CANCELLED'])['transactions'][0]
            + ['orderDetails' => ['orderId' => $order->getRef(), 'mode' => PayzenEmbedded::platformMode()]];
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private function report(Order $order, array $transaction, string $source): void
    {
        if ('notification' === $source) {
            $this->wrapper()->processPaymentResponse($this->notificationOf($order, $transaction));

            return;
        }

        $client = new RecordingGetClient($this->dispatcher(), $this->getService(LockFactory::class), null);
        $client->listed = [$transaction];
        $client->getTransaction($this->reread($order));
    }
}
