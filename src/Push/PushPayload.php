<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * It is available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this file
 *
 *  @author    Buckaroo.nl <plugins@buckaroo.nl>
 *  @copyright Copyright (c) Buckaroo B.V.
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

namespace Buckaroo\PrestaShop\Src\Push;

use Buckaroo\Config\Config;
use Buckaroo\Handlers\HMAC\Validator;
use Buckaroo\Handlers\Reply\ReplyHandler;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * A Buckaroo push or return as the module reads it.
 *
 * Buckaroo posts a push as form fields (brq_*) or, when the merchant picks JSON
 * in the Buckaroo Plaza, as a JSON body signed in the Authorization header.
 * Both are read through the same form field names, so the return controller
 * handles them alike (BTI-2093).
 */
final class PushPayload
{
    private const FORMAT_FORM = 'form';
    private const FORMAT_JSON = 'json';

    /** @var string */
    private $format;

    /** @var array<string,mixed> the fields as received, for the signature check */
    private $fields;

    /** @var array<string,mixed> the fields as the module reads them */
    private $values;

    /** @var string */
    private $body;

    /** @var string */
    private $authHeader;

    /** @var string */
    private $uri;

    /**
     * @param array<string,mixed> $fields
     */
    private function __construct(string $format, array $fields, string $body = '', string $authHeader = '', string $uri = '')
    {
        $this->format = $format;
        $this->fields = $fields;
        $this->values = $format === self::FORMAT_FORM ? self::normalizeFormFields($fields) : $fields;
        $this->body = $body;
        $this->authHeader = $authHeader;
        $this->uri = $uri;
    }

    /**
     * The push or return of the current request.
     */
    public static function fromRequest(): self
    {
        $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
        $values = \Tools::getAllValues();
        // Only read the body when the request carries no form push.
        $body = self::hasFormFields($values) ? '' : self::readBody();

        return self::fromRequestParts($values, $contentType, $body, self::readAuthHeader(), self::readUri());
    }

    /**
     * @param array<string,mixed> $values GET and POST values
     */
    public static function fromRequestParts(array $values, string $contentType, string $body, string $authHeader, string $uri): self
    {
        if (!self::hasFormFields($values) && self::isJsonRequest($contentType, $body)) {
            return self::fromJson($body, $authHeader, $uri);
        }

        return self::fromForm($values);
    }

    /**
     * @param array<string,mixed> $values
     */
    public static function fromForm(array $values): self
    {
        return new self(self::FORMAT_FORM, $values);
    }

    /**
     * @param string $body the raw request body, exactly as signed
     * @param string $authHeader the Authorization header ("hmac websitekey:hash:nonce:time")
     * @param string $uri the URL Buckaroo posted to
     */
    public static function fromJson(string $body, string $authHeader, string $uri): self
    {
        $data = json_decode($body, true);

        return new self(
            self::FORMAT_JSON,
            is_array($data) ? JsonPushFields::map($data) : [],
            $body,
            $authHeader,
            $uri
        );
    }

    public function isJson(): bool
    {
        return $this->format === self::FORMAT_JSON;
    }

    /**
     * A field by its form push name, e.g. brq_statuscode or ADD_cid.
     *
     * @return mixed|null
     */
    public function get(string $key)
    {
        return $this->values[$key] ?? null;
    }

    /**
     * The fields Buckaroo sent (brq_*, ADD_*, CUST_*), without the shop's own
     * routing parameters such as fc, module and controller.
     *
     * @return array<string,mixed>
     */
    public function all(): array
    {
        return array_filter($this->values, static function ($key) {
            return self::isReplyField((string) $key);
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Whether Buckaroo signed this push with the merchant's secret key: the
     * brq_signature for a form push, the HMAC Authorization header for JSON.
     *
     * @throws \Throwable when the SDK cannot read the reply
     */
    public function isSignatureValid(Config $config): bool
    {
        if ($this->isJson()) {
            // The HMAC covers the body bytes as sent. Hash the raw body: decoding
            // and encoding it again can change number or escape formatting.
            return $this->body !== ''
                && (new Validator($config))->validate($this->authHeader, $this->uri, 'POST', $this->body);
        }

        $handler = new ReplyHandler($config, $this->fields);
        $handler->validate();

        return $handler->isValid();
    }

    /**
     * The response object is dumped to the debug log. Push fields carry
     * customer data (IBAN, name, iDIN BIN) and the signature, so the dump
     * lists field names only; the parsed values are on the response itself.
     *
     * @return array<string,mixed>
     */
    public function __debugInfo(): array
    {
        return ['format' => $this->format, 'fields' => array_keys($this->fields)];
    }

    /**
     * The SDK compares each form field with HTML entities decoded. Read the
     * fields the same way, so the module uses the values that were checked.
     *
     * @param array<string,mixed> $fields
     *
     * @return array<string,mixed>
     */
    private static function normalizeFormFields(array $fields): array
    {
        foreach ($fields as $key => $value) {
            if (is_string($value) && self::isReplyField((string) $key)) {
                $fields[$key] = html_entity_decode($value);
            }
        }

        return $fields;
    }

    private static function isReplyField(string $key): bool
    {
        return in_array(strtolower(explode('_', $key)[0]), ['brq', 'add', 'cust'], true);
    }

    /**
     * @param array<string,mixed> $values
     */
    private static function hasFormFields(array $values): bool
    {
        foreach (array_keys($values) as $key) {
            if (stripos((string) $key, 'brq_') === 0) {
                return true;
            }
        }

        return false;
    }

    private static function isJsonRequest(string $contentType, string $body): bool
    {
        if (stripos($contentType, 'application/json') !== false) {
            return true;
        }

        // Some servers drop the content type; recognise the body itself.
        $data = json_decode($body, true);

        return is_array($data) && (isset($data['Transaction']) || isset($data['DataRequest']));
    }

    private static function readBody(): string
    {
        $body = file_get_contents('php://input');

        return is_string($body) ? $body : '';
    }

    private static function readAuthHeader(): string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (!empty($_SERVER[$key]) && is_string($_SERVER[$key])) {
                return $_SERVER[$key];
            }
        }

        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strtolower((string) $name) === 'authorization' && is_string($value)) {
                    return $value;
                }
            }
        }

        return '';
    }

    private static function readUri(): string
    {
        return self::uriFromServer($_SERVER);
    }

    /**
     * The URL as Buckaroo called it, from the request's Host and path.
     *
     * The SDK strips a leading scheme before hashing with a pattern that, on a
     * scheme-less URL whose host has no dot (localhost:8080), removes the host
     * instead. Prefix a scheme so only the scheme is stripped; which one does
     * not matter, as it is never hashed.
     *
     * Behind a reverse proxy the public host is in X-Forwarded-Host, which
     * PrestaShop's Tools::getHttpHost() prefers as well.
     *
     * @param array<string,mixed> $server
     */
    public static function uriFromServer(array $server): string
    {
        $forwardedHost = trim(explode(',', (string) ($server['HTTP_X_FORWARDED_HOST'] ?? ''))[0]);
        $host = $forwardedHost !== '' ? $forwardedHost : (string) ($server['HTTP_HOST'] ?? '');
        $path = (string) ($server['REQUEST_URI'] ?? '');

        return $host === '' ? '' : 'https://' . $host . $path;
    }
}
