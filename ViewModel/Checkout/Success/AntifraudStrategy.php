<?php

/**
 *
 *
 *
 *
 *
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this extension to newer
 * version in the future.
 *
 * @category    Koin
 * @package     Koin_Payment
 *
 *
 */

declare(strict_types=1);

namespace Koin\Payment\ViewModel\Checkout\Success;

use Koin\Payment\Helper\Data as HelperData;
use Koin\Payment\Helper\Order as HelperOrder;
use Magento\Checkout\Model\Session;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

class AntifraudStrategy implements ArgumentInterface
{
    private const ACTION_ORDER_VIEW = 'sales_order_view';
    private const STRATEGY_ROUTE_PATH = 'koin/payment/antifraudstrategy';

    public function __construct(
        private Session                  $checkoutSession,
        private UrlInterface             $urlBuilder,
        private HelperData               $helperData,
        private OrderRepositoryInterface $orderRepository,
        private RequestInterface         $request,
        private LoggerInterface          $logger,
        private HelperOrder              $helperOrder,
        private CustomerSession          $customerSession,
        private ?OrderInterface          $order = null
    )
    {
    }

    private function getOrder(): ?OrderInterface
    {
        if ($this->order) {
            return $this->order;
        }

        $this->order = $this->request->getFullActionName() === self::ACTION_ORDER_VIEW
            ? $this->getOrderFromRequest()
            : $this->getOrderFromCheckoutSession();

        return $this->order;
    }

    private function getOrderFromRequest(): ?OrderInterface
    {
        $orderId = $this->request->getParam('order_id');

        if (!$orderId) {
            return null;
        }

        try {
            $order = $this->orderRepository->get((int)$orderId);
            $customerId = (int)$this->customerSession->getCustomerId();

            return $customerId && $customerId === (int)$order->getCustomerId() ? $order : null;
        } catch (NoSuchEntityException $e) {
            $this->logger->warning('Order not found in repository', [
                'order_id' => $orderId,
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return null;
        } catch (\Exception $e) {
            $this->logger->error('Unexpected error loading order from repository', [
                'order_id' => $orderId,
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return null;
        }
    }

    private function getOrderFromCheckoutSession(): ?OrderInterface
    {
        try {
            $order = $this->checkoutSession->getLastRealOrder();

            if (!$order || !$order->getEntityId()) {
                $this->logger->debug('No valid order found in checkout session');
                return null;
            }

            return $order;
        } catch (LocalizedException $e) {
            $this->logger->warning('Error retrieving order from checkout session', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return null;
        }
    }

    public function getStrategyLink(): string
    {
        $order = $this->getOrder();

        if (!$order) {
            return '';
        }

        $payment = $order->getPayment();

        if (!$payment) {
            $this->logger->debug('No payment found for order', [
                'order_id' => $order->getEntityId()
            ]);
            return '';
        }

        $strategyLink = $payment->getAdditionalInformation(HelperOrder::ANTIFRAUD_STRATEGY_LINK);

        return $this->helperOrder->getStrategyLink(['link' => $strategyLink]) ?? '';
    }

    public function getAntifraudStrategyUrl(): string
    {
        $order = $this->getOrder();

        if (!$order || !$order->getEntityId()) {
            return '';
        }

        return $this->urlBuilder->getUrl(
            self::STRATEGY_ROUTE_PATH,
            ['oId' => $order->getEntityId()]
        );
    }

    public function isPending(): bool
    {
        $order = $this->getOrder();

        if (!$order) {
            return false;
        }

        if ($order->getState() === Order::STATE_CANCELED) {
            return false;
        }

        $payment = $order->getPayment();
        if ($payment && $this->helperOrder->hasPaymentAntifraud($payment)) {
            return !$this->helperOrder->isPaymentAntifraudResolved($payment);
        }

        $orderStatus = $order->getStatus();
        $pendingStatuses = $this->getPendingStatuses();

        return in_array($orderStatus, $pendingStatuses, true);
    }

    public function isStrategiesEnabled(): bool
    {
        return (bool)$this->helperData->getAntifraudConfig('active_strategy');
    }

    public function getPendingStatuses(): array
    {
        $statusConfig = $this->helperData->getAntifraudConfig('order_status');

        if (empty($statusConfig) || !is_string($statusConfig)) {
            return [];
        }

        return explode(',', $statusConfig);
    }
}
