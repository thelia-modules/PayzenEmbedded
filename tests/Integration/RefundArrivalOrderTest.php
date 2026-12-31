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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Lock\LockFactory;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Enum\RefundReason;
use Thelia\Domain\Payment\Exception\PaymentProviderUnreachableException;
use Thelia\Domain\Payment\Exception\PaymentRefusedException;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Domain\Payment\Service\PaymentTransactionTotalsReader;
use Thelia\Model\Order;

/**
 * A refund reaches the journal by the answer to Thelia, by its notification and by a refresh, in any
 * order and more than once: one line per refund PayZen made, whichever came first.
 */
final class RefundArrivalOrderTest extends RefundIntegrationTestCase
{
    private const ASKED = 'eeee0000000000000000000000000001';

    private const SAME_AMOUNT = 'eeee0000000000000000000000000002';

    private const SMALLER = 'eeee0000000000000000000000000003';

    /**
     * @return iterable<string, array{bool, list<string>}>
     */
    public static function arrivals(): iterable
    {
        $orders = [['asked', 'same', 'smaller'], ['asked', 'smaller', 'same'], ['same', 'asked', 'smaller'], ['same', 'smaller', 'asked'], ['smaller', 'asked', 'same'], ['smaller', 'same', 'asked']];

        foreach ([true, false] as $answered) {
            foreach ($orders as $order) {
                foreach (range(0, 3) as $refreshAt) {
                    $events = $order;
                    array_splice($events, $refreshAt, 0, ['refresh']);

                    yield ($answered ? 'answered' : 'unanswered').', '.implode(' ', $events) => [$answered, $events];
                }
            }
        }
    }

    /**
     * @param list<string> $events
     */
    #[DataProvider('arrivals')]
    public function testEveryPartialRefundIsWrittenOnceWhateverComesFirst(bool $answered, array $events): void
    {
        [$order, $debit] = $this->paidOrder();
        $credits = [
            'asked' => $this->credit($order, $debit, self::ASKED, 3000),
            'same' => $this->credit($order, $debit, self::SAME_AMOUNT, 3000),
            'smaller' => $this->credit($order, $debit, self::SMALLER, 2000),
        ];
        $this->askThelia($order, 30.0, $answered ? $credits['asked'] : null);
        $this->platform->listed = [$this->platform->listed[0], ...array_values($credits)];

        foreach ([...$events, ...$events] as $event) {
            'refresh' === $event ? $this->refresh($order) : $this->notify($order, $credits[$event]);
        }

        self::assertSame([self::ASKED => '30.000000', self::SAME_AMOUNT => '30.000000', self::SMALLER => '20.000000'], $this->succeededRefunds($order));
        self::assertCount(3, $this->journal($order, PaymentTransactionType::REFUND), 'No line is left waiting.');
        self::assertSame('20.000000', $this->refundable($order));
        self::assertTrue($this->reread($order)->isPaid(false));
    }

    public function testARunningRefundWhoseAnswerWasLostTakesTheLineTheliaWrote(): void
    {
        foreach (['notification', 'refresh'] as $source) {
            [$order, $debit] = $this->paidOrder();
            $uuid = bin2hex(random_bytes(16));
            $running = $this->credit($order, $debit, $uuid, 3000, 'RUNNING');
            $this->askThelia($order, 30.0, null);
            $this->platform->listed[] = $running;

            'refresh' === $source ? $this->refresh($order) : $this->notify($order, $running);

            $refunds = $this->journal($order, PaymentTransactionType::REFUND);
            self::assertCount(1, $refunds, $source);
            self::assertTrue($refunds[0]->isPending());
            self::assertSame($uuid, $refunds[0]->getPspReference());
            self::assertSame('70.000000', $this->refundable($order), $source);

            $this->notify($order, ['status' => 'PAID'] + $running);
            $this->notify($order, $running);

            self::assertSame([$uuid => '30.000000'], $this->succeededRefunds($order));
            self::assertCount(1, $this->journal($order, PaymentTransactionType::REFUND), $source);
        }
    }

    public function testARefundInFullStillRunningSettlesTheOrderOnceItsNotificationComes(): void
    {
        [$order, $debit] = $this->paidOrder();
        $running = $this->credit($order, $debit, self::ASKED, 10000, 'RUNNING');
        $this->askThelia($order, 100.0, $running);

        self::assertTrue($this->reread($order)->isPaid(false), 'Nothing given back yet.');

        $this->notify($order, ['status' => 'PAID'] + $running);

        self::assertSame([self::ASKED => '100.000000'], $this->succeededRefunds($order));
        self::assertCount(1, $this->journal($order, PaymentTransactionType::REFUND));
        self::assertTrue($this->reread($order)->isRefunded());
    }

    public function testANotificationThatOvertakesTheAnswerLeavesOneLine(): void
    {
        foreach ([3000 => '70.000000', 10000 => '0.000000'] as $amount => $left) {
            foreach (['PAID', 'RUNNING'] as $notified) {
                foreach (['PAID', 'RUNNING'] as $answered) {
                    $case = \sprintf('%d notified %s, answered %s', $amount, $notified, $answered);
                    [$order, $debit] = $this->paidOrder();
                    $uuid = bin2hex(random_bytes(16));
                    $credit = $this->credit($order, $debit, $uuid, $amount);
                    $this->platform->meanwhile = fn () => $this->notify($order, ['status' => $notified] + $credit);

                    $this->askThelia($order, $amount / 100, ['status' => $answered] + $credit);
                    $this->platform->meanwhile = null;

                    $refunds = $this->journal($order, PaymentTransactionType::REFUND);
                    self::assertCount(1, $refunds, $case);
                    self::assertSame($uuid, $refunds[0]->getPspReference(), $case);
                    self::assertSame($left, $this->refundable($order), $case);
                    self::assertSame('RUNNING' === $notified && 'RUNNING' === $answered, $refunds[0]->isPending(), $case);
                    self::assertSame(10000 === $amount && !$refunds[0]->isPending(), $this->reread($order)->isRefunded(), $case);
                }
            }
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function refusals(): iterable
    {
        yield 'as they happened' => [['refused', 'accepted', 'refresh']];
        yield 'the refusal last' => [['accepted', 'refused', 'refresh']];
        yield 'a refresh only' => [['refresh']];
        yield 'a refresh first' => [['refresh', 'refused', 'accepted']];
    }

    /**
     * @param list<string> $events
     */
    #[DataProvider('refusals')]
    public function testARefundRefusedThenAcceptedForTheSameAmountIsCountedOnce(array $events): void
    {
        [$order, $debit] = $this->paidOrder();
        $credits = [
            'refused' => $this->credit($order, $debit, self::ASKED, 3000, 'UNPAID', ['errorCode' => 'PSP_097', 'errorMessage' => 'Refused by the bank']),
            'accepted' => $this->credit($order, $debit, self::SAME_AMOUNT, 3000),
        ];

        try {
            $this->askThelia($order, 30.0, $credits['refused']);
            self::fail('The refusal must reach the dialog.');
        } catch (PaymentRefusedException) {
        }

        $this->askThelia($order, 30.0, $credits['accepted']);

        foreach ($events as $event) {
            'refresh' === $event ? $this->refresh($order) : $this->notify($order, $credits[$event]);
        }

        self::assertSame([self::SAME_AMOUNT => '30.000000'], $this->succeededRefunds($order));
        $refunds = $this->journal($order, PaymentTransactionType::REFUND);
        self::assertCount(2, $refunds);
        self::assertSame(PaymentTransactionState::FAILED->value, $refunds[0]->getState());
        self::assertSame(self::ASKED, $refunds[0]->getPspReference());
        self::assertSame('70.000000', $this->refundable($order));
    }

    private function askThelia(Order $order, float $amount, ?array $answer): void
    {
        $this->platform->refundAnswer = null === $answer ? new LyraException('Connection reset') : ['status' => 'SUCCESS', 'answer' => $answer];

        try {
            $this->getService(PaymentRefundService::class)->refund($this->reread($order), $amount, RefundReason::Other);
            self::assertNotNull($answer);
        } catch (PaymentProviderUnreachableException $unreachable) {
            self::assertNull($answer, 'The answer was recorded: '.$unreachable->getMessage());
        }
    }

    private function notify(Order $order, array $transaction): void
    {
        $this->wrapper()->processPaymentResponse($this->notificationOf($order, $transaction));
    }

    private function refresh(Order $order): void
    {
        $client = new RecordingGetClient($this->dispatcher(), $this->getService(LockFactory::class), null);
        $client->listed = $this->platform->listed;
        $client->getTransaction($this->reread($order));
    }

    /**
     * @return array<string, string> the amount of each refund given back, by the uuid it is filed under
     */
    private function succeededRefunds(Order $order): array
    {
        $refunds = [];

        foreach ($this->journal($order, PaymentTransactionType::REFUND) as $line) {
            if ($line->isSucceeded()) {
                $refunds[(string) $line->getPspReference()] = $line->getAmount();
            }
        }

        ksort($refunds);

        return $refunds;
    }

    private function refundable(Order $order): string
    {
        return $this->getService(PaymentTransactionTotalsReader::class)->forOrder((int) $order->getId())->refundable();
    }
}
