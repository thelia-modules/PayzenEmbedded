<?php
/*************************************************************************************/
/*                                                                                   */
/*      Thelia 2 PayZen Embedded payment module                                      */
/*                                                                                   */
/*      Copyright (c) Lyra Networks                                                  */
/*                                                                                   */
/*      For the full copyright and license information, please view the LICENSE.txt  */
/*      file that was distributed with this source code.                             */
/*                                                                                   */
/*************************************************************************************/

/**
 * Manage confirmation email sent to customer after payment.
 *
 * Created by Franck Allimant, CQFDev <franck@cqfdev.fr>
 * Date: 23/05/2019 17:12
 */
namespace PayzenEmbedded\EventListener;

use PayzenEmbedded\PayzenEmbedded;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\OrderStatusQuery;

class SendConfirmationEmail implements EventSubscriberInterface
{
    /** @var MailerFactory */
    protected $mailer;

    public function __construct(MailerFactory $mailer)
    {
        $this->mailer = $mailer;
    }

    public static function getSubscribedEvents(): array
    {
        return array(
            // After the core (Thelia\Action\Order, 128) has written the new status: isPaid() reads it.
            TheliaEvents::ORDER_UPDATE_STATUS           => array("updateStatus", 126),
            TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL => array("sendConfirmationEmail", 129)
        );
    }

    /**
     * @param OrderEvent $event
     *
     * @throws \Exception if the message cannot be loaded.
     */
    public function sendConfirmationEmail(OrderEvent $event)
    {
        if (PayzenEmbedded::getConfigValue('send_confirmation_message_only_if_paid')) {
            // We send the order confirmation email only if the order is paid
            $order = $event->getOrder();

            if (! $order->isPaid() && $order->getPaymentModuleId() == PayzenEmbedded::getModuleId()) {
                $event->stopPropagation();
            }
        }
    }

    /**
     * Checks if order payment module is paypal and if order new status is paid, send an email to the customer.
     *
     * @param OrderEvent $event
     * @param $eventName
     * @param EventDispatcherInterface $dispatcher
     *
     * @throws \Propel\Runtime\Exception\PropelException
     */
    public function updateStatus(OrderEvent $event, $eventName, EventDispatcherInterface $dispatcher)
    {
        $order = $event->getOrder();

        if ($order->isPaid() && !$this->wasAlreadyPaid($event) && $order->getPaymentModuleId() === PayzenEmbedded::getModuleId()) {
            if (PayzenEmbedded::getConfigValue('send_payment_confirmation_message')) {
                $this->mailer->sendEmailToCustomer(
                    PayzenEmbedded::CONFIRMATION_MESSAGE_NAME,
                    $order->getCustomer(),
                    [
                        'order_id'  => $order->getId(),
                        'order_ref' => $order->getRef()
                    ]
                );
            }

            // Send also confirmation email if required.
            if (PayzenEmbedded::getConfigValue('send_confirmation_message_only_if_paid')) {
                // Clone the event just in case somebody make a stopPropagatation() during dispaching.
                // We don't want to stop the propagation of ORDER_UPDATE_STATUS event (isn't it Bertrand ? ;-)
                $clonedEvent = clone $event;
                $dispatcher->dispatch($clonedEvent, TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL);
            }
        }
    }

    /**
     * Whether the order was paid before this change: a parcel leaving or a preparation starting moves an
     * order between statuses that all stand for a paid one, and the payment was confirmed on the first.
     */
    private function wasAlreadyPaid(OrderEvent $event): bool
    {
        $previousStatusId = $event->getPreviousStatusId();

        return null !== $previousStatusId
            && true === OrderStatusQuery::create()->findPk($previousStatusId)?->isPaid(false);
    }
}
