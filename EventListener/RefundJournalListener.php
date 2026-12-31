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

namespace PayzenEmbedded\EventListener;

use PayzenEmbedded\Event\RefundReportedEvent;
use PayzenEmbedded\Event\TransactionReportedEvent;
use PayzenEmbedded\LyraClient\RefundAmount;
use PayzenEmbedded\LyraClient\RefundLedger;
use PayzenEmbedded\LyraClient\TransactionHistoryReader;
use PayzenEmbedded\LyraClient\TransactionOutcome;
use PayzenEmbedded\PayzenEmbedded;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Exception\PaymentException;
use Thelia\Domain\Payment\Exception\PaymentJournalBusyException;
use Thelia\Domain\Payment\Service\PaymentAmount;
use Thelia\Domain\Payment\Service\PaymentTransactionRecorder;
use Thelia\Domain\Payment\Service\PaymentTransactionTotalsReader;
use Thelia\Log\Tlog;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentTransactionQuery;

/**
 * Writes to Thelia's payment journal the refunds the platform reports, whatever the validation mode,
 * under the uuid of the refund transaction. The only writer of them: a refund Thelia asked and wrote
 * pending takes that uuid and its outcome, one made from the PayZen back-office is written, pending as
 * long as the platform processes it, and the same one reported again writes nothing twice.
 *
 * A journal another worker holds past the wait fails the notification, which the platform replays.
 * Any other refusal of the journal is logged and leaves the notification answered: replaying it
 * would meet the same refusal for ever.
 */
final readonly class RefundJournalListener implements EventSubscriberInterface
{
    public function __construct(
        private PaymentTransactionRecorder $recorder,
        private PaymentTransactionTotalsReader $totalsReader,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            PayzenEmbedded::REFUND_REPORTED_EVENT => ['onRefundReported', 128],
            PayzenEmbedded::PAYMENT_CANCELLED_EVENT => ['onPaymentCancelled', 128],
        ];
    }

    public function onRefundReported(RefundReportedEvent $event): void
    {
        $order = $event->getOrder();
        $answer = $event->getAnswer();
        $refund = TransactionOutcome::fromAnswer($answer);

        if (!$refund->isCredit() || '' === $refund->uuid) {
            return;
        }

        // Decided and written under one lock: the answer of the platform to Thelia and its notification
        // may bring the same refund at the same time.
        $this->underTheJournalLock($order, $refund, fn () => $this->write($order, $refund, $answer));
    }

    /**
     * A payment not remitted yet is given back by its cancellation: the platform creates no refund, and the
     * line Thelia wrote is filed under the uuid of the payment, as when the platform answers.
     */
    public function onPaymentCancelled(TransactionReportedEvent $event): void
    {
        $order = $event->getOrder();
        $payment = TransactionOutcome::fromAnswer($event->getAnswer());

        if ('' === $payment->uuid || $payment->uuid !== (string) $order->getTransactionRef()) {
            return;
        }

        $this->underTheJournalLock($order, $payment, function () use ($order, $payment): void {
            $amount = RefundAmount::format($payment->amount, (string) $order->getCurrency()->getCode());
            $asked = OrderPaymentTransactionQuery::create()->findPendingWithoutReference((int) $order->getId(), PaymentTransactionType::REFUND, $amount);

            // Only a line whose call got no answer, which the core notes on it: one still being answered is
            // settled by the answer, once the module set the order cancelled.
            if (1 === \count($asked) && null !== $asked->getFirst()->getErrorCode()) {
                $this->recorder->settle($asked->getFirst(), PaymentTransactionState::SUCCEEDED, $payment->uuid, moduleCode: PayzenEmbedded::getModuleCode());
            }
        });
    }

    private function underTheJournalLock(Order $order, TransactionOutcome $refund, callable $work): void
    {
        try {
            $this->recorder->withOrderLock($order, $work);
        } catch (PaymentJournalBusyException $busy) {
            throw $busy;
        } catch (PaymentException $refusal) {
            Tlog::getInstance()->error(\sprintf('Order %s: the payment journal refused refund %s: %s', (string) $order->getRef(), $refund->uuid, $refusal->getMessage()));
        }
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function write(Order $order, TransactionOutcome $refund, array $answer): void
    {
        $orderId = (int) $order->getId();
        $amount = RefundAmount::format($refund->amount, (string) $order->getCurrency()->getCode());

        if (null === OrderPaymentTransactionQuery::create()->findByReference($orderId, PaymentTransactionType::REFUND, $refund->uuid)) {
            $asked = OrderPaymentTransactionQuery::create()->findPendingWithoutReference($orderId, PaymentTransactionType::REFUND, $amount);

            if ($refund->isRunning() && \count($asked) > 0) {
                // Thelia asked for it and waits for its answer: the recorder gives an outcome to such a line,
                // and would write a second one for a refund still running. Two lines cannot be told apart:
                // both already hold their amount.
                if (1 === \count($asked)) {
                    $this->recorder->attachReference($asked->getFirst(), $refund->uuid);
                }

                return;
            }

            if (0 === \count($asked) && !$this->givesBackWhatTheJournalHolds($order, $refund)) {
                return;
            }
        }

        match ($refund->status) {
            TransactionOutcome::STATUS_PAID => $this->recorder->recordRefund(
                $order,
                $amount,
                $refund->uuid,
                PaymentTransactionState::SUCCEEDED,
                OrderPaymentTransactionQuery::create()->findLatestSucceededCapture($orderId),
                PayzenEmbedded::getModuleCode(),
            ),
            TransactionOutcome::STATUS_RUNNING => $this->recorder->recordRefund(
                $order,
                $amount,
                $refund->uuid,
                PaymentTransactionState::PENDING,
                OrderPaymentTransactionQuery::create()->findLatestSucceededCapture($orderId),
                PayzenEmbedded::getModuleCode(),
            ),
            TransactionOutcome::STATUS_UNPAID => $this->recorder->recordRefund(
                $order,
                $amount,
                $refund->uuid,
                PaymentTransactionState::FAILED,
                null,
                PayzenEmbedded::getModuleCode(),
                self::stringOrNull($answer['detailedErrorCode'] ?? $answer['errorCode'] ?? null),
                self::stringOrNull($answer['detailedErrorMessage'] ?? $answer['errorMessage'] ?? null),
            ),
            default => null,
        };
    }

    /**
     * Whether the refund, one the journal does not know, gives back money the journal still counts as taken.
     */
    private function givesBackWhatTheJournalHolds(Order $order, TransactionOutcome $refund): bool
    {
        $orderId = (int) $order->getId();
        $transactions = (new TransactionHistoryReader())->outcomesOf($order);
        // The answer to a refund may not repeat the payment it gives back: the history knows it.
        $payment = $refund->parentUuid ?? self::paymentInHistory($transactions, $refund->uuid);

        // Paid twice, the order keeps the money of the other payment: the capture in the journal stands for it,
        // whichever of the two it was written from.
        if (null !== $payment && RefundLedger::fromTransactions($transactions, $payment)->otherPaymentsLeft > 0) {
            return false;
        }

        $captures = OrderPaymentTransactionQuery::create()
            ->filterByOrderId($orderId)
            ->filterByType(PaymentTransactionType::CAPTURE->value)
            ->filterByState(PaymentTransactionState::SUCCEEDED->value);

        // A capture without a reference is the one of an order marked paid by hand: it stands for any payment.
        if (null !== $payment && $payment !== (string) $order->getTransactionRef()) {
            $captures->filterByPspReference($payment)->_or()->filterByPspReference(null, Criteria::ISNULL);
        }

        return $captures->exists() && PaymentAmount::isPositive($this->totalsReader->forOrder($orderId)->refundable());
    }

    /**
     * @param list<TransactionOutcome> $transactions
     */
    private static function paymentInHistory(array $transactions, string $refundUuid): ?string
    {
        foreach ($transactions as $transaction) {
            if ($transaction->uuid === $refundUuid) {
                return $transaction->parentUuid;
            }
        }

        return null;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if (!\is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return '' === $value ? null : $value;
    }
}
