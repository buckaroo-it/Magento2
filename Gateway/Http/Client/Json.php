<?php
/**
 * Buckaroo Magento 2 payment module (https://www.buckaroo.eu/)
 *
 * Copyright (c) Buckaroo B.V.
 * See LICENSE for license details.
 *
 * Support: support@buckaroo.nl
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   MIT
 */

namespace Buckaroo\Magento2\Gateway\Http\Client;

use Buckaroo\Magento2\Helper\Data;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Logging\LogSanitizer;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

class Json implements ResetAfterRequestInterface
{
    /**
     * @var Curl
     */
    private $client;

    /**
     * @var BuckarooLoggerInterface
     */
    private $logger;

    /**
     * @var string
     */
    private $secretKey = '';

    /**
     * @var string
     */
    private $websiteKey = '';

    /**
     * @param Curl                    $client
     * @param BuckarooLoggerInterface $logger
     */
    public function __construct(
        Curl $client,
        BuckarooLoggerInterface $logger
    ) {
        $this->client = $client;
        $this->logger = $logger;
    }

    /**
     * Create post request to payment engine
     *
     * @param array      $data
     * @param string|int $mode
     *
     * @return false|mixed
     */
    public function doRequest(array $data, $mode)
    {
        $urls = $this->getUrls($mode);

        $this->logger->addDebug(sprintf(
            '[HTTP_JSON] | [Gateway] | [%s:%s] - Create post request to payment engine | request: %s',
            __METHOD__,
            __LINE__,
            LogSanitizer::export($data)
        ));

        $options = $this->getOptions($urls['uri'], $urls['uri2'], $data, 'POST');
        $this->client->setOptions($options);

        return $this->getResponse($urls['uri'], $data);
    }

    /**
     * Create cancel request to payment engine
     *
     * @param string $key
     * @param int    $mode
     * @param string $secretKey
     * @param string $websiteKey
     *
     * @return false|mixed
     */
    public function doCancelRequest($key, $mode, $secretKey, $websiteKey)
    {
        $this->setSecretKey($secretKey);
        $this->setWebsiteKey($websiteKey);
        $urls = $this->getUrls($mode, 'cancel', $key);

        $options = $this->getOptions($urls['uri'], $urls['uri2'], [], 'GET');
        $this->client->setOptions($options);

        return $this->getResponse($urls['uri']);
    }

    /**
     * Create a status request on transaction by transaction_id
     *
     * @param string $transactionId
     * @param int    $mode
     */
    public function doStatusRequest($transactionId, $mode)
    {
        $urls = $this->getUrls($mode, 'status', $transactionId);

        $options = $this->getOptions($urls['uri'], $urls['uri2'], [], 'GET');
        $this->client->setOptions($options);

        $this->logger->addDebug(sprintf(
            '[HTTP_JSON] | [Gateway] | [%s:%s] - Create a status request by transaction_id | request: %s',
            __METHOD__,
            __LINE__,
            LogSanitizer::export(['url' => $urls['uri'], 'transactionId' => $transactionId])
        ));

        return $this->getResponse($urls['uri']);
    }

    /**
     * Get CURL options
     *
     * @param string $uri
     * @param string $uri2
     * @param array  $data
     * @param string $httpMethod
     *
     * @return array
     */
    public function getOptions(string $uri, string $uri2, array $data, string $httpMethod): array
    {
        $timeStamp = time();
        $nonce = $this->stringRandom();
        $json = \json_encode($data, JSON_PRETTY_PRINT);
        // phpcs:disable
        $md5 = md5($json, true);
        // phpcs:enable
        $encodedContent = base64_encode($md5);

        $rawData = $this->websiteKey . $httpMethod . $uri2 . $timeStamp . $nonce . $encodedContent;
        $hash = hash_hmac('sha256', $rawData, $this->secretKey, true);
        $hmac = base64_encode($hash);

        $hmacFull = $this->websiteKey . ':' . $hmac . ':' . $nonce . ':' . $timeStamp;

        $headers = [
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
            'Authorization: hmac ' . $hmacFull,
        ];

        return [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'Magento2',
            CURLOPT_URL => $uri,
            CURLOPT_CUSTOMREQUEST => $httpMethod,
            CURLOPT_POSTFIELDS => $json,
            // Magento's Curl client waits up to 300 s by default
            CURLOPT_CONNECTTIMEOUT => Account::HTTP_CONNECT_TIMEOUT_DEFAULT,
            CURLOPT_TIMEOUT => Account::HTTP_TIMEOUT_DEFAULT,
        ];
    }

    /**
     * Get a random nonce from a cryptographically secure source
     *
     * @param int $length
     *
     * @return string
     */
    private function stringRandom($length = 16)
    {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $max = strlen($chars) - 1;
        $str = '';

        for ($i = 0; $i < $length; $i++) {
            $str .= $chars[random_int(0, $max)];
        }

        return $str;
    }

    /**
     * Get Client status
     *
     * @return int
     */
    public function getStatus()
    {
        return $this->client->getStatus();
    }

    /**
     * Set Buckaroo Secret Key
     *
     * @param string $secretKey
     */
    public function setSecretKey($secretKey)
    {
        $this->secretKey = $secretKey;
    }

    /**
     * Set Merchant Key
     *
     * @param string $websiteKey
     */
    public function setWebsiteKey($websiteKey)
    {
        $this->websiteKey = $websiteKey;
    }

    /**
     * Get Response after JSON request
     *
     * @param string $uri
     * @param array  $data
     *
     * @return false|mixed
     */
    public function getResponse(string $uri, array $data = [])
    {
        try {
            if (!empty($data)) {
                $this->client->post($uri, $data);
            } else {
                $this->client->get($uri);
            }

            $response = json_decode($this->client->getBody(), true);
        } catch (\Exception $e) {
            $this->logger->addError(sprintf(
                '[HTTP_JSON] | [Gateway] | [%s:%s] - Get Response after JSON request | [ERROR]: %s',
                __METHOD__,
                __LINE__,
                LogSanitizer::singleLine($e->getMessage())
            ));
            return false;
        }

        $this->logger->addDebug(sprintf(
            '[HTTP_JSON] | [Gateway] | [%s:%s] - Get Response after JSON request | response: %s',
            __METHOD__,
            __LINE__,
            LogSanitizer::export(['response' => $response, 'clientStatus' => $this->client->getStatus()])
        ));

        return $response;
    }

    /**
     * Get URLs by mode and action
     *
     * @param string|int $mode
     * @param string     $action
     * @param string     $transactionId
     *
     * @return array
     */
    private function getUrls($mode, string $action = '', string $transactionId = ''): array
    {

        $url = ($mode == Data::MODE_LIVE) ? 'checkout.buckaroo.nl' : 'testcheckout.buckaroo.nl';
        $url .= '/json/Transaction';

        if (!empty($action)) {
            $url .= '/' . $action;
        }

        if (!empty($transactionId)) {
            $url .= '/' . $transactionId;
        }

        return [
            'uri' => 'https://' . $url,
            'uri2' => strtolower(rawurlencode($url))
        ];
    }

    /**
     * Forget the previous request's data (GraphQL Application Server)
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->secretKey = '';
        $this->websiteKey = '';
    }
}
