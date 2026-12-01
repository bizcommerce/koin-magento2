<?php

declare(strict_types=1);

/**
 * Biz
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Biz.com license that is
 * available through the world-wide-web at this URL:
 * https://www.bizcommerce.com.br/LICENSE.txt
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this extension to newer
 * version in the future.
 *
 * @category    Biz
 * @package     Koin_Payment
 * @copyright   Copyright (c) Biz (https://www.bizcommerce.com.br/)
 * @license     https://www.bizcommerce.com.br/LICENSE.txt
 */

namespace Koin\Payment\Controller\Payment;

use Koin\Payment\Helper\Antifraud as AntifraudHelper;
use Koin\Payment\Helper\Order as OrderHelper;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Response\Http;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

class AntifraudStrategy extends Action implements HttpGetActionInterface
{
    public function __construct(
        Context                            $context,
        protected JsonFactory              $resultJsonFactory,
        protected Json                     $json,
        protected OrderRepositoryInterface $orderRepository,
        protected Http                     $response,
        protected AntifraudHelper          $antifraudHelper,
        protected OrderHelper              $orderHelper,
        protected CheckoutSession          $checkoutSession,
        protected CustomerSession          $customerSession,
        protected LoggerInterface          $logger
    )
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $order = $this->getAuthorizedOrder((string)$this->getRequest()->getParam('oId'));
        if (!$order) {
            $this->response->setHttpResponseCode(404);
            return $this->response;
        }

        $orderId = (string)$order->getEntityId();
        $isSSE = $this->getRequest()->getParam('SSE');

        return $isSSE ? $this->sseDataChecking($orderId) : $this->dataChecking($orderId);
    }

    private function getAuthorizedOrder(string $orderId): ?OrderInterface
    {
        if (!ctype_digit($orderId)) {
            return null;
        }

        try {
            $order = $this->orderRepository->get((int)$orderId);
        } catch (NoSuchEntityException) {
            return null;
        }

        if ((int)$this->checkoutSession->getLastOrderId() === (int)$order->getEntityId()) {
            return $order;
        }

        $customerId = (int)$this->customerSession->getCustomerId();

        return $customerId && $customerId === (int)$order->getCustomerId() ? $order : null;
    }

    private function hasReturn(string $orderId, ?OrderInterface $order = null): bool
    {
        if (!$order) {
            $order = $this->orderRepository->get($orderId);
        }

        if ($order->getState() === Order::STATE_CANCELED) {
            return true;
        }

        $antifraudStatus = $order->getData(AntifraudHelper::KOIN_ANTIFRAUD_STATUS);
        if (in_array($antifraudStatus, [AntifraudHelper::APPROVED_STATUS, AntifraudHelper::REJECTED_STATUS], true)) {
            return true;
        }

        $payment = $order->getPayment();
        if ($payment && $this->orderHelper->hasPaymentAntifraud($payment)) {
            return $this->orderHelper->isPaymentAntifraudResolved($payment);
        }

        return false;
    }

    private function sseDataChecking(string $orderId): Http
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $limit = 60;
        for ($i = 0; $i < $limit; $i++) {
            $this->response->setHeader('Content-Type', 'text/event-stream', true);
            $this->response->setHeader('Connection', 'keep-alive', true);
            $this->response->setHeader('Cache-Control', 'no-cache', true);
            $this->response->setHeader('X-Accel-Buffering', 'no', true);

            try {
                if (method_exists($this->orderRepository, '_resetState')) {
                    $this->orderRepository->_resetState();
                }
                $order = $this->orderRepository->get($orderId);
                $hasReturn = $this->hasReturn($orderId, $order);

                $result = [
                    'order_id' => $order->getId(),
                    'has_return' => $hasReturn,
                ];

                $data = "event: koin-payment-antifraud-strategy\n" .
                    "data: " . $this->json->serialize($result) . "\n\n";

                $this->response->setBody($data);
                $this->response->sendResponse();
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();

                if ($hasReturn) {
                    break;
                }

                sleep(5);
                if (method_exists($this->response, '_resetState')) {
                    $this->response->_resetState();
                }
            } catch (\Exception $e) {
                $this->logger->error('Koin antifraud strategy SSE: ' . $e->getMessage(), ['order_id' => $orderId]);
                $this->response->setBody("event: error\ndata: " . $this->json->serialize(['error' => 'unavailable']) . "\n\n");
                $this->response->sendResponse();
                return $this->response;
            }
        }
        return $this->response;
    }

    private function dataChecking(string $orderId): \Magento\Framework\Controller\Result\Json
    {
        /** @var \Magento\Framework\Controller\Result\Json $resultJson */
        $resultJson = $this->resultJsonFactory->create();
        $hasReturn = $this->hasReturn($orderId);

        return $resultJson->setData([
            'order_id' => $orderId,
            'has_return' => $hasReturn,
        ]);
    }
}
