<?php

namespace Clerk\Clerk\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Psr\Log\LoggerInterface;
use Clerk\Clerk\Controller\Logger\ClerkLogger;
use Magento\Store\Model\ScopeInterface;

class Api
{
    /**
     * @var LoggerInterface
     */
    protected $clerk_logger;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var string
     */
    protected $baseurl = 'https://api.clerk.io/v2/';

    /**
     * @var RequestInterface
     */
    protected $requestInterface;

    /**
     * Api constructor
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param \Magento\Framework\App\RequestInterface $requestInterface
     */
    public function __construct(
        LoggerInterface $logger,
        ScopeConfigInterface $scopeConfig,
        ClerkLogger $Clerklogger,
        \Magento\Framework\App\RequestInterface $requestInterface
    ) {
        $this->clerk_logger = $Clerklogger;
        $this->logger = $logger;
        $this->scopeConfig = $scopeConfig;
        $this->requestInterface = $requestInterface;
    }

    /**
     * Add product
     */
    public function addProduct($params, $store_id = null)
    {
        try {
            $params = [
                'products' => [$params],
            ];

            $this->post('product/add', $params, $store_id);
            $this->clerk_logger->log('Added Product', ['response' => $params]);

        } catch (\Exception $e) {

            $this->clerk_logger->error('Adding Products Error', ['error' => $e->getMessage()]);

        }
    }

    /**
     * Add several products to one store in a single request
     *
     * @param array[] $products
     * @param int|string $store_id
     * @return void
     */
    public function addProducts(array $products, $store_id = null)
    {
        $products = array_values($products);
        if (empty($products)) {
            return;
        }
        $ids = array_map(fn ($product) => $product['id'] ?? null, $products);

        try {
            // A store view without Clerk set up (Real-Time Updates is on by default) would fail on every stock change,
            // and Clerk answers a missing private key with a ParsingError that looks like a bad product.
            $keys = $this->getDefaultParams($store_id);
            if ((string)($keys['key'] ?? '') === '' || (string)($keys['private_key'] ?? '') === '') {
                $this->clerk_logger->log('Products not sent, the store view has no Clerk keys', ['ids' => $ids, 'store' => $store_id]);
                return;
            }

            $response = $this->post('product/add', ['products' => $products], $store_id);
            $decoded = is_string($response) ? json_decode($response, true) : null;
            if (is_array($decoded) && ($decoded['status'] ?? null) === 'ok') {
                $this->clerk_logger->log('Added Products', ['ids' => $ids]);
                return;
            }

            // Clerk rejects the whole request when one product is invalid (ParsingError); resend one by one so only
            // that one is lost. Other errors (a wrong or missing key, an internal error) would fail for every product
            // again, and no answer at all (timeout, network) would only multiply the wait.
            if (is_array($decoded) && ($decoded['type'] ?? null) === 'ParsingError' && count($products) > 1) {
                $this->clerk_logger->error('Adding Products Error, retrying one by one', ['ids' => $ids, 'response' => $decoded]);
                foreach ($products as $product) {
                    // As a batch of one, a rejection is logged with the product's ID and Clerk's answer.
                    $this->addProducts([$product], $store_id);
                }
                return;
            }

            $this->clerk_logger->error('Adding Products Error', ['ids' => $ids, 'response' => $response]);
        } catch (\Exception $e) {
            $this->clerk_logger->error('Adding Products Error', ['ids' => $ids, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Perform a POST request
     *
     * @param string $endpoint
     * @param array $params
     * @throws \Exception
     */
    protected function post($endpoint, $params = [], $store_id = null)
    {
        try {

            $params = array_merge($this->getDefaultParams($store_id), $params);

            $url = $this->baseurl . $endpoint;

            $response = $this->_curl_post($url, $params);

            return $response;

        } catch (\Exception $e) {

            $this->clerk_logger->error('POST Request Error', ['error' => $e->getMessage()]);

        }
    }

    /**
     * @param resource|\CurlHandle $curl
     * @return void
     */
    private function logTimeout($curl)
    {
        if (curl_errno($curl) !== CURLE_OPERATION_TIMEDOUT) {
            return;
        }

        $url = curl_getinfo($curl, CURLINFO_EFFECTIVE_URL);
        $url = is_string($url) ? strtok($url, '?') : '';

        $this->clerk_logger->error('Clerk API request timed out', [
            'error' => 'Clerk did not respond within 60 seconds',
            'url' => $url,
        ]);
    }

    private function getDefaultParams($store_id = null)
    {
        if (null === $store_id) {
            $_params = $this->requestInterface->getParams();
            $scope_id = '0';
            $scope = 'default';
            if (array_key_exists('website', $_params)) {
                $scope = 'website';
                $scope_id = $_params[$scope];
            }
            if (array_key_exists('store', $_params)) {
                $scope = 'store';
                $scope_id = $_params[$scope];
            }
        } else {
            $scope = 'store';
            $scope_id = $store_id;
        }

        return [
            'key' => $this->scopeConfig->getValue(Config::XML_PATH_PUBLIC_KEY, $scope, $scope_id),
            'private_key' => $this->scopeConfig->getValue(Config::XML_PATH_PRIVATE_KEY, $scope, $scope_id),
        ];
    }

    /**
     * Remove product
     *
     * @param $productId
     * @throws \Exception
     */
    public function removeProduct($productId, $store_id = null)
    {
        try {

            $params = [
                'products' => json_encode([(string) $productId]),
            ];

            $this->get('product/remove', $params, $store_id);
            $this->clerk_logger->log('Removed Product', ['response' => $params]);

        } catch (\Exception $e) {

            $this->clerk_logger->error('Removing Products Error', ['error' => $e->getMessage()]);

        }
    }


    /**
     * @param $orderIncrementId
     * @param $product_id
     * @param $quantity
     * @return void
     */
    public function returnProduct($orderIncrementId, $product_id, $quantity, $store_id)
    {
        try {
            $params = [
                'product' => (string) $product_id,
                'order' => (string) $orderIncrementId,
                'quantity' => (int) $quantity
            ];
            $this->get('log/returned', $params, $store_id);
            $this->clerk_logger->log('Returned Product', ['response' => $params]);
        } catch (\Exception $e) {
            $this->clerk_logger->error('Returning Products Error', ['error' => $e->getMessage()]);
        }

    }
    private function _curl_get($url, $params = [])
    {
        try {

            if (!empty($params)) {
                $params = is_array($params) ? http_build_query($params) : $params;
                $url = $url . '?' . $params;
            }
            $curl = curl_init($url);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_TIMEOUT, 60);
            $response = curl_exec($curl);
            $this->logTimeout($curl);
            curl_close($curl);
            return $response;

        } catch (\Exception $e) {

            $this->clerk_logger->error('GET Request Error', ['error' => $e->getMessage()]);

        }
    }

    private function _curl_post($url, $params = [])
    {
        try {

            $curl = curl_init($url);
            curl_setopt($curl, CURLOPT_POST, true);
            if (!empty($params)) {
                curl_setopt($curl, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($params, true));
            }
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_TIMEOUT, 60);
            $response = curl_exec($curl);
            $this->logTimeout($curl);
            curl_close($curl);
            return $response;

        } catch (\Exception $e) {

            $this->clerk_logger->error('POST Request Error', ['error' => $e->getMessage()]);

        }
    }

    /**
     * Perform a GET request
     *
     * @param string $endpoint
     * @param array $params
     * @throws \Exception
     */
    private function get($endpoint, $params = [], $store_id = null)
    {
        try {

            $params = array_merge($this->getDefaultParams($store_id), $params);

            $url = $this->baseurl . $endpoint;

            $response = $this->_curl_get($url, $params);

            return $response;

        } catch (\Exception $e) {

            $this->clerk_logger->error('GET Request Error', ['error' => $e->getMessage()]);

        }
    }

    /**
     * Validate public & private key
     *
     * @param $publicKey
     * @param $privateKey
     * @return string
     * @throws \Exception
     */
    public function keysValid($publicKey, $privateKey)
    {
        try {

            $params = [
                'key' => $publicKey,
                'private_key' => $privateKey,
            ];

            return $this->get('client/account/info', $params);

        } catch (\Exception $e) {

            $this->clerk_logger->error('Key Validation Error', ['error' => $e->getMessage()]);

        }
    }

    /**
     * Get available facet attributes
     *
     * @throws \Exception
     */
    public function getFacetAttributes()
    {
        try {

            $facetAttributesResponse = $this->get('product/facets');
            if ($facetAttributesResponse) {
                return json_decode($facetAttributesResponse);
            }

        } catch (\Exception $e) {

            $this->clerk_logger->error('Getting Facet Attributes Error', ['error' => $e->getMessage()]);

        }
    }

    public function getEndpointForContent($contentId)
    {
        try {

            $contentResult = json_decode($this->getContent());

            if ($contentResult) {

                foreach ($contentResult->contents as $content) {

                    if ($content->type !== 'html') {

                        continue;

                    }

                    if ($content->id === $contentId) {

                        return $content->api;

                    }
                }
            }

        } catch (\Exception $e) {

            $this->clerk_logger->error('Getting Endpoint For Content Error', ['error' => $e->getMessage()]);

        }
    }

    /**
     * Get Clerk Content
     *
     * @param int $storeId
     * @return string
     * @throws \Exception
     */
    public function getContent($storeId = null)
    {
        try {
            $_params = $this->requestInterface->getParams();
            $scope_id = '0';
            $scope = 'default';
            if (array_key_exists('website', $_params)) {
                $scope = 'website';
                $scope_id = $_params[$scope];
            }
            if (array_key_exists('store', $_params)) {
                $scope = 'store';
                $scope_id = $_params[$scope];
            }
            $params = [
                'key' => $this->scopeConfig->getValue(Config::XML_PATH_PUBLIC_KEY, $scope, $scope_id),
                'private_key' => $this->scopeConfig->getValue(Config::XML_PATH_PRIVATE_KEY, $scope, $scope_id),
            ];

            return $this->get('client/account/content/list', $params);

        } catch (\Exception $e) {

            $this->clerk_logger->error('Getting Content Error', ['error' => $e->getMessage()]);

        }
    }

    /**
     * Validate token with Clerk
     *
     * @param string $token_string
     * @param string $publicKey
     * @throws \Exception
     * @return array
     */
    public function verifyToken($token_string = null, $publicKey = null)
    {
        if (!$token_string || !$publicKey) {
            return false;
        }

        try {
            $query_params = array(
                'token' => $token_string,
                'key' => $publicKey,
            );

            $url = $this->baseurl . 'token/verify';
            $response = $this->_curl_get($url, $query_params);

            $decodedResponse = json_decode($response, true);

            return (array) $decodedResponse;

        } catch (\Exception $e) {

            $this->logger->error(' Communicator "postTokenVerification"', ['error' => $e->getMessage()]);

        }
    }

    public function getParametersForEndpoint($endpoint)
    {
        $endpointMap = [
            'search/search' => [
                'query',
                'limit'
            ],
            'search/predictive' => [
                'query',
                'limit'
            ],
            'search/categories' => [
                'query',
                'limit'
            ],
            'search/suggestions' => [
                'query',
                'limit'
            ],
            'search/popular' => [
                'query',
                'limit'
            ],
            'recommendations/popular' => [
                'limit'
            ],
            'recommendations/trending' => [
                'limit'
            ],
            'recommendations/new' => [
                'limit'
            ],
            'recommendations/specific' => [
                'limit'
            ],
            'recommendations/currently_watched' => [
                'limit'
            ],
            'recommendations/recently_bought' => [
                'limit'
            ],
            'recommendations/keywords' => [
                'limit',
                'keywords'
            ],
            'recommendations/complementary' => [
                'limit',
                'products'
            ],
            'recommendations/substituting' => [
                'limit',
                'products'
            ],
            'recommendations/bundle' => [
                'limit',
                'products'
            ],
            'recommendations/category/popular' => [
                'limit',
                'category'
            ],
            'recommendations/category/trending' => [
                'limit',
                'category'
            ],
            'recommendations/category/new' => [
                'limit',
                'category'
            ],
            'recommendations/category/complementary' => [
                'limit',
                'category'
            ],

            'recommendations/visitor/history' => [
                'limit',
            ],
            'recommendations/visitor/complementary' => [
                'limit',
            ],
            'recommendations/visitor/substituting' => [
                'limit',
            ],
            'recommendations/customer/history' => [
                'limit',
                'email'
            ],
            'recommendations/customer/complementary' => [
                'limit',
                'email'
            ],
            'recommendations/customer/substituting' => [
                'limit',
                'email'
            ],
        ];

        if (array_key_exists($endpoint, $endpointMap)) {
            return $endpointMap[$endpoint];
        }

        return ['limit'];
    }



}
