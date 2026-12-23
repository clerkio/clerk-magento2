<?php

namespace Clerk\Clerk\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\State;
use Psr\Log\LoggerInterface;

/**
 * Runs order, credit memo and stock product syncs after the response is sent, so a slow Clerk API never blocks
 * checkout or the integration that saved the stock.
 *
 * Store ID 0 means every store the product is assigned to.
 */
class DeferredProductSync
{
    /**
     * @var ProductRealtimeSynchronizer
     */
    protected $productRealtimeSynchronizer;

    /**
     * @var GuestCustomerContext
     */
    protected $guestCustomerContext;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * UserContextInterface::USER_TYPE_CUSTOMER
     */
    const USER_TYPE_CUSTOMER = 3;

    /**
     * @var State
     */
    protected $appState;

    /**
     * @var UserContextInterface
     */
    protected $userContext;

    /**
     * Product IDs waiting to be synced, keyed by store ID.
     *
     * @var array
     */
    protected $pending = [];

    /**
     * @var bool
     */
    protected $shutdownRegistered = false;

    public function __construct(
        ProductRealtimeSynchronizer $productRealtimeSynchronizer,
        GuestCustomerContext $guestCustomerContext,
        LoggerInterface $logger,
        State $appState,
        UserContextInterface $userContext
    ) {
        $this->productRealtimeSynchronizer = $productRealtimeSynchronizer;
        $this->guestCustomerContext = $guestCustomerContext;
        $this->logger = $logger;
        $this->appState = $appState;
        $this->userContext = $userContext;
    }

    /**
     * Queue products for sync at the end of the request.
     *
     * @param int[] $productIds
     * @param int|string $storeId
     * @return void
     */
    public function add(array $productIds, $storeId)
    {
        // Cron and CLI have nobody waiting on a response, and long-running consumers may never shut down.
        if ($this->isCli()) {
            $this->sync($productIds, $storeId);
            return;
        }

        // Only a buyer's request can leak their prices; an integration's API call must not start a session.
        if ($this->mayHaveBuyer()) {
            try {
                $this->guestCustomerContext->capture();
            } catch (\Throwable $e) {
                // This runs inside checkout, so it must never throw.
                $this->logger->error('Clerk could not read the customer session: ' . $e->getMessage());
            }
        }
        foreach ($productIds as $productId) {
            $this->pending[$storeId][] = $productId;
        }

        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            $this->registerShutdown();
        }
    }

    /**
     * Send the response to the customer, then sync the queued products.
     *
     * @return void
     */
    public function flush()
    {
        $pending = $this->pending;
        $this->pending = [];
        if (empty($pending)) {
            return;
        }

        // Store 0 already syncs every store, so a product queued there is not sent again for a single store.
        if (isset($pending[0])) {
            $everyStore = array_flip(array_map('strval', $pending[0]));
            foreach ($pending as $storeId => $productIds) {
                if ($storeId == 0) {
                    continue;
                }
                $pending[$storeId] = array_values(array_filter(
                    $productIds,
                    fn ($productId) => !isset($everyStore[(string)$productId])
                ));
                if (empty($pending[$storeId])) {
                    unset($pending[$storeId]);
                }
            }
        }

        // Release the session lock first, or the checkout success page waits for the sync anyway.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        // Prices are computed during the sync, and must be the catalogue's, not the buyer's.
        try {
            $this->guestCustomerContext->run(function () use ($pending) {
                foreach ($pending as $storeId => $productIds) {
                    $this->sync($productIds, $storeId);
                }
            });
        } catch (\Throwable $e) {
            $this->logger->error('Clerk realtime product sync failed: ' . $e->getMessage());
        }
    }

    /**
     * @param int[] $productIds
     * @param int|string $storeId
     * @return void
     */
    protected function sync(array $productIds, $storeId)
    {
        try {
            $this->productRealtimeSynchronizer->syncProductIds($productIds, $storeId);
        } catch (\Throwable $e) {
            // Nothing upstream catches errors this late, so log instead of letting them surface.
            $this->logger->error('Clerk realtime product sync failed: ' . $e->getMessage());
        }
    }

    /**
     * @return bool
     */
    protected function mayHaveBuyer()
    {
        try {
            $area = $this->appState->getAreaCode();
        } catch (\Throwable $e) {
            // No area set (some CLI and setup paths): there is no buyer either.
            return false;
        }
        if ($area === 'frontend') {
            return true;
        }
        if (in_array($area, ['adminhtml', 'crontab'], true)) {
            return false;
        }
        // REST, SOAP and GraphQL: a logged-in buyer (Luma's carts/mine checkout, a PWA's GraphQL order) is in the
        // customer session; an integration or admin token call like StoreFeeder's has no buyer.
        try {
            return (int)$this->userContext->getUserType() === self::USER_TYPE_CUSTOMER;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @return bool
     */
    protected function isCli()
    {
        return PHP_SAPI === 'cli';
    }

    /**
     * @return void
     */
    protected function registerShutdown()
    {
        register_shutdown_function([$this, 'flush']);
    }
}
