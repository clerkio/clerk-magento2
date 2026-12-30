<?php

namespace Clerk\Clerk\Test\Unit\Model;

use Clerk\Clerk\Model\Api;
use PHPUnit\Framework\TestCase;

class ApiAddProductsTest extends TestCase
{
    public function testAcceptedBatchIsOneRequest(): void
    {
        $api = $this->api(['{"status": "ok"}']);

        $api->addProducts([['id' => 1], ['id' => 2]], 3);

        $this->assertSame([['product/add', [1, 2], 3]], $api->requests);
        $this->assertSame([], $api->logger->errors);
    }

    public function testRejectedBatchIsResentOneByOneSoOnlyTheBadProductIsLost(): void
    {
        // Clerk rejects the whole request when one product is invalid.
        $api = $this->api([
            '{"status": "error", "type": "ParsingError", "message": "Syntax error in the following products: []", "error_reference": ""}',
            '{"status": "ok"}',
            '{"status": "error"}',
            '{"status": "ok"}',
        ]);

        $api->addProducts([['id' => 1], ['id' => 2], ['id' => 3]], 3);

        $this->assertSame(
            [['product/add', [1, 2, 3], 3], ['product/add', [1], 3], ['product/add', [2], 3], ['product/add', [3], 3]],
            $api->requests
        );
        // The merchant can see which product Clerk rejected.
        $this->assertSame(
            [['Adding Products Error, retrying one by one', [1, 2, 3]], ['Adding Products Error', [2]]],
            $api->logger->errorIds
        );
    }

    public function testStoreViewWithoutBothKeysSendsNothing(): void
    {
        // Clerk answers a null private key with a ParsingError, which would look like a bad product.
        foreach ([['pub', null], ['pub', ''], [null, 'priv']] as [$public, $private]) {
            $api = $this->api(['{"status": "ok"}'], ['key' => $public, 'private_key' => $private]);

            $api->addProducts([['id' => 1], ['id' => 2]], 3);

            $this->assertSame([], $api->requests);
            $this->assertSame([], $api->logger->errors);
        }
    }

    public function testBatchRejectedForAWrongKeyIsNotResent(): void
    {
        // Real-Time Updates is on by default in every store view, also those without Clerk keys.
        foreach ([
            '{"status": "error", "type": "AuthenticationError", "message": "Invalid API key", "error_reference": ""}',
            '{"status": "error", "type": "InternalError", "message": "An internal error occurred.", "error_reference": "x"}',
        ] as $response) {
            $api = $this->api([$response]);

            $api->addProducts([['id' => 1], ['id' => 2]], 3);

            $this->assertSame([['product/add', [1, 2], 3]], $api->requests, $response);
            $this->assertSame(['Adding Products Error'], $api->logger->errors, $response);
        }
    }

    public function testNoAnswerIsLoggedNotRetried(): void
    {
        // A timeout already cost 60 seconds; retrying each product would multiply that.
        $api = $this->api([false]);

        $api->addProducts([['id' => 1], ['id' => 2]], 3);

        $this->assertSame([['product/add', [1, 2], 3]], $api->requests);
        $this->assertSame(['Adding Products Error'], $api->logger->errors);
    }

    public function testEmptyBatchSendsNothing(): void
    {
        $api = $this->api([]);

        $api->addProducts([], 3);

        $this->assertSame([], $api->requests);
    }

    private function api(array $responses, array $keys = ['key' => 'pub', 'private_key' => 'priv']): Api
    {
        $logger = new class {
            public array $errors = [];
            public array $errorIds = [];

            public function log($message, $context = [])
            {
            }

            public function error($message, $context = [])
            {
                $this->errors[] = $message;
                $this->errorIds[] = [$message, $context['ids'] ?? null];
            }
        };
        $config = new class ($keys) {
            public function __construct(private array $keys)
            {
            }

            public function getValue($path, $scope = null, $scopeId = null)
            {
                return [
                    \Clerk\Clerk\Model\Config::XML_PATH_PUBLIC_KEY => $this->keys['key'],
                    \Clerk\Clerk\Model\Config::XML_PATH_PRIVATE_KEY => $this->keys['private_key'],
                ][$path] ?? null;
            }
        };

        return new class ($responses, $logger, $config) extends Api {
            public array $requests = [];

            public function __construct(private array $responses, $logger, $config)
            {
                $this->clerk_logger = $logger;
                $this->scopeConfig = $config;
            }

            public function __get($name)
            {
                return $name === 'logger' ? $this->clerk_logger : null;
            }

            protected function post($endpoint, $params = [], $store_id = null)
            {
                $this->requests[] = [$endpoint, array_map(fn ($p) => $p['id'], $params['products']), $store_id];
                return array_shift($this->responses);
            }
        };
    }
}
