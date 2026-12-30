<?php

namespace Clerk\Clerk\Test\Unit\Model;

use Clerk\Clerk\Model\DeferredProductSync;
use Clerk\Clerk\Model\GuestCustomerContext;
use Clerk\Clerk\Model\ProductRealtimeSynchronizer;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\State;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DeferredProductSyncTest extends TestCase
{
    public function testWebRequestWaitsForShutdownAndSyncsOncePerStore(): void
    {
        $synchronizer = $this->synchronizer();
        $sync = $this->deferredSync($synchronizer, $this->logger(), false);

        $sync->add([10, 11], 1);
        $sync->add([12], 1);
        $sync->add([20], 2);

        $this->assertSame([], $synchronizer->calls, 'nothing is sent to Clerk during the request');
        $this->assertSame(1, $sync->shutdownRegistrations);

        $sync->flush();
        $sync->flush();

        $this->assertSame([
            [[10, 11, 12], 1],
            [[20], 2],
        ], $synchronizer->calls);
    }

    public function testCliSyncsImmediately(): void
    {
        $synchronizer = $this->synchronizer();
        $sync = $this->deferredSync($synchronizer, $this->logger(), true);

        $sync->add([10], 1);

        $this->assertSame([[[10], 1]], $synchronizer->calls);
        $this->assertSame(0, $sync->shutdownRegistrations);
    }

    public function testErrorsAreLoggedNotThrown(): void
    {
        $synchronizer = $this->synchronizer(new \TypeError('boom'));
        $logger = $this->logger();
        $sync = $this->deferredSync($synchronizer, $logger, false);

        $sync->add([10], 1);
        $sync->flush();

        $this->assertSame(['Clerk realtime product sync failed: boom'], $logger->errors);
    }

    public function testDeferredSyncRunsAsAGuest(): void
    {
        $guest = $this->guestContext();
        $synchronizer = $this->synchronizer(null, $guest);
        $sync = $this->deferredSync($synchronizer, $this->logger(), false, $guest);

        $sync->add([10], 1);
        $this->assertSame(1, $guest->captures, 'the buyer is captured during the request');

        $sync->flush();
        $this->assertSame([true], $synchronizer->ranAsGuest);
    }

    public function testCustomerSessionFailureDoesNotBreakCheckout(): void
    {
        $guest = $this->guestContext(new \RuntimeException('Area code not set'));
        $synchronizer = $this->synchronizer();
        $logger = $this->logger();
        $sync = $this->deferredSync($synchronizer, $logger, false, $guest);

        $sync->add([10], 1);
        $sync->flush();

        $this->assertSame(['Clerk could not read the customer session: Area code not set'], $logger->errors);
        $this->assertSame([[[10], 1]], $synchronizer->calls);
    }

    public function testIntegrationAndAdminCallsDoNotStartACustomerSession(): void
    {
        // StoreFeeder's REST call (integration token), an admin save or cron has no buyer; reading would start a session.
        $cases = [
            ['webapi_rest', UserContextInterface::USER_TYPE_INTEGRATION],
            ['webapi_rest', UserContextInterface::USER_TYPE_ADMIN],
            ['webapi_rest', UserContextInterface::USER_TYPE_GUEST],
            ['graphql', UserContextInterface::USER_TYPE_GUEST],
            ['adminhtml', UserContextInterface::USER_TYPE_ADMIN],
            ['crontab', null],
            [null, null],
        ];
        foreach ($cases as [$area, $userType]) {
            $guest = $this->guestContext();
            $synchronizer = $this->synchronizer();
            $sync = $this->deferredSync($synchronizer, $this->logger(), false, $guest, $area, $userType);

            $sync->add([10], 0);
            $sync->flush();

            $this->assertSame(0, $guest->captures, (string)$area);
            $this->assertSame([[[10], 0]], $synchronizer->calls, (string)$area);
        }
    }

    public function testBuyerIsCapturedOnStorefrontRestAndGraphQlCheckouts(): void
    {
        // Luma places orders through REST carts/mine and PWA through GraphQL; both carry the buyer in the session.
        $cases = [
            ['frontend', null],
            ['webapi_rest', UserContextInterface::USER_TYPE_CUSTOMER],
            ['graphql', UserContextInterface::USER_TYPE_CUSTOMER],
        ];
        foreach ($cases as [$area, $userType]) {
            $guest = $this->guestContext();
            $this->deferredSync($this->synchronizer(), $this->logger(), false, $guest, $area, $userType)->add([10], 1);

            $this->assertSame(1, $guest->captures, $area);
        }
    }

    public function testGraphQlOrderFromLoggedInBuyerIsSyncedAsGuest(): void
    {
        // The tester's case: a PWA places an order through GraphQL as a logged-in B2B buyer.
        $guest = $this->guestContext();
        $synchronizer = $this->synchronizer(null, $guest);
        $sync = $this->deferredSync($synchronizer, $this->logger(), false, $guest, 'graphql', UserContextInterface::USER_TYPE_CUSTOMER);

        $sync->add([10], 1);
        $sync->flush();

        $this->assertSame(1, $guest->captures, 'the GraphQL buyer is captured during the request');
        $this->assertSame([true], $synchronizer->ranAsGuest, 'prices are computed as a guest, not as the buyer');
    }

    public function testAllStoresQueueCoversSingleStoreQueues(): void
    {
        // An order (store 1) and a stock save (all stores) for product 10 in one request.
        $synchronizer = $this->synchronizer();
        $sync = $this->deferredSync($synchronizer, $this->logger(), false);

        $sync->add([10, 11], 1);
        $sync->add([10, 12], 0);
        $sync->add([10], 2);
        $sync->flush();

        $this->assertSame([
            [[11], 1],
            [[10, 12], 0],
        ], $synchronizer->calls);
    }

    private function deferredSync(
        ProductRealtimeSynchronizer $synchronizer,
        LoggerInterface $logger,
        bool $cli,
        ?GuestCustomerContext $guest = null,
        ?string $area = 'frontend',
        ?int $userType = null
    ): DeferredProductSync {
        $userContext = new class ($userType) implements UserContextInterface {
            public function __construct(private ?int $userType)
            {
            }

            public function getUserId()
            {
                return null;
            }

            public function getUserType()
            {
                return $this->userType;
            }
        };
        $state = new class ($area) extends State {
            public function __construct(private ?string $area)
            {
            }

            public function getAreaCode()
            {
                if ($this->area === null) {
                    throw new \RuntimeException('Area code is not set');
                }
                return $this->area;
            }
        };

        return new class ($synchronizer, $guest ?? $this->guestContext(), $logger, $state, $userContext, $cli) extends DeferredProductSync {
            public int $shutdownRegistrations = 0;

            public function __construct(
                ProductRealtimeSynchronizer $synchronizer,
                GuestCustomerContext $guest,
                LoggerInterface $logger,
                State $state,
                UserContextInterface $userContext,
                private bool $cli
            ) {
                parent::__construct($synchronizer, $guest, $logger, $state, $userContext);
            }

            protected function isCli()
            {
                return $this->cli;
            }

            protected function registerShutdown()
            {
                $this->shutdownRegistrations++;
            }
        };
    }

    private function synchronizer(?\Throwable $error = null, ?object $guest = null): ProductRealtimeSynchronizer
    {
        return new class ($error, $guest) extends ProductRealtimeSynchronizer {
            public array $calls = [];
            public array $ranAsGuest = [];

            public function __construct(private ?\Throwable $error, private ?object $guest)
            {
            }

            public function syncProductIds(array $productIds, $storeId)
            {
                if ($this->error) {
                    throw $this->error;
                }
                $this->calls[] = [$productIds, $storeId];
                if ($this->guest) {
                    $this->ranAsGuest[] = $this->guest->active;
                }
            }
        };
    }

    private function guestContext(?\Throwable $captureError = null): GuestCustomerContext
    {
        return new class ($captureError) extends GuestCustomerContext {
            public int $captures = 0;
            public bool $active = false;

            public function __construct(private ?\Throwable $captureError)
            {
            }

            public function capture()
            {
                $this->captures++;
                if ($this->captureError) {
                    throw $this->captureError;
                }
            }

            public function run(callable $callback)
            {
                $this->active = true;
                try {
                    return $callback();
                } finally {
                    $this->active = false;
                }
            }
        };
    }

    private function logger(): LoggerInterface
    {
        return new class implements LoggerInterface {
            public array $errors = [];

            public function error($message, array $context = [])
            {
                $this->errors[] = $message;
            }
        };
    }
}
