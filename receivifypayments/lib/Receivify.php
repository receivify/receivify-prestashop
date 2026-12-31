<?php
/**
 * Receivify PHP SDK — the reusable core every PHP cart integration wraps
 * (WooCommerce, OpenCart, PrestaShop, Magento, or a custom store).
 *
 * Implements the frozen v1 surface described by `openapi.yaml`:
 *
 *   invoices     createInvoice / getInvoice / listInvoices / cancelInvoice / bulkCancelInvoices
 *   forwarding   createAddress / getAddress / listAddresses / updateAddress / disableAddress
 *   catalogue    listTickers / listAssets
 *   webhooks     getWebhookSecretState / rotateWebhookSecret
 *                verifyWebhook / parseWebhook / readWebhook
 *
 * Three things that are easy to get wrong, and are therefore not optional here:
 *
 *   1. `verifyWebhook()` takes an ARRAY of secrets. Rotation keeps the previous
 *      secret valid for a grace window, so during a rotation TWO secrets are
 *      legitimately valid. A single string is still accepted and normalised to a
 *      one-element list.
 *   2. Verification runs over the RAW request body bytes (`php://input`). Never
 *      re-encode the JSON first — `json_encode(json_decode($body))` changes key
 *      order, spacing and escaping, and the HMAC will not match.
 *   3. Every money field is an exact-integer base-unit STRING (satoshis, wei, …).
 *      Never cast one to a float. Use `Receivify::fromBaseUnits()` for display.
 *
 * Requires PHP 7.4+ and ext-curl. No other dependencies. MIT.
 *
 * @see https://receivify.io
 */

/* ------------------------------------------------------------------ errors */

/** Base class for everything this SDK throws. */
class ReceivifyException extends Exception
{
}

/** The request never completed: DNS, TLS, connect or read timeout. */
class ReceivifyConnectionError extends ReceivifyException
{
}

/** A webhook did not verify (bad signature, stale timestamp, missing header). */
class ReceivifySignatureVerificationError extends ReceivifyException
{
}

/**
 * The API answered with `{ error: "<code>", detail: "<sentence>" }`.
 *
 * The raw `error` code is always preserved on `getErrorCode()`, so a code this
 * SDK has never heard of arrives as a plain `ReceivifyApiError` instead of
 * crashing an older client. Branch on the CODE, never on `detail` — the wording
 * is explicitly not part of the frozen contract.
 */
class ReceivifyApiError extends ReceivifyException
{
    /** @var string */
    protected $errorCode;
    /** @var string */
    protected $detail;
    /** @var int */
    protected $statusCode;
    /** @var array<string,string> */
    protected $responseHeaders;
    /** @var string */
    protected $responseBody;

    public function __construct(
        string $errorCode,
        string $detail,
        int $statusCode,
        array $responseHeaders = [],
        string $responseBody = ''
    ) {
        $label = $errorCode !== '' ? $errorCode : 'http_' . $statusCode;
        parent::__construct('Receivify [' . $label . '] ' . $detail, $statusCode);
        $this->errorCode = $errorCode;
        $this->detail = $detail;
        $this->statusCode = $statusCode;
        $this->responseHeaders = $responseHeaders;
        $this->responseBody = $responseBody;
    }

    /** The frozen `error` code, verbatim. `''` when the body was not conforming. */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /** The human sentence. For logs and developers — do not branch on it. */
    public function getDetail(): string
    {
        return $this->detail;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /** @return array<string,string> lower-cased header names */
    public function getResponseHeaders(): array
    {
        return $this->responseHeaders;
    }

    public function getResponseBody(): string
    {
        return $this->responseBody;
    }

    /** True when simply trying again later is a sane response. */
    public function isRetryable(): bool
    {
        return in_array(
            $this->errorCode,
            ['rate_limited', 'internal', 'upstream_error', 'rate_unavailable'],
            true
        );
    }
}

/* 400 — malformed request: bad JSON, a missing field, a value that failed validation. */
class ReceivifyBadRequestError extends ReceivifyApiError
{
}
/* 400 — the forwarding ticker is unknown, misspelled, or not offered here. */
class ReceivifyBadTickerError extends ReceivifyApiError
{
}
/* 400 — the destination address is not valid for that ticker/chain. */
class ReceivifyBadDestinationError extends ReceivifyApiError
{
}
/* 400 — the asset is enabled but its settlement backend cannot accept it now. */
class ReceivifyAssetUnavailableError extends ReceivifyApiError
{
}
/* 400 — below the economic floor: forwarding would cost more than it earns. */
class ReceivifyAmountTooLowError extends ReceivifyApiError
{
}
/* 400 — the merchant account is suspended and cannot create new resources. */
class ReceivifySuspendedError extends ReceivifyApiError
{
}
/* 400 — a per-account quota for this resource is already at its maximum. */
class ReceivifyLimitExceededError extends ReceivifyApiError
{
}
/* 400 — the supplied two-factor (TOTP) code is not valid. */
class ReceivifyInvalidCodeError extends ReceivifyApiError
{
}
/* 400 — two-factor enrolment has not been started yet. */
class ReceivifyNoSetupError extends ReceivifyApiError
{
}
/* 400 — two-factor authentication is not enabled on this account. */
class ReceivifyNotEnabledError extends ReceivifyApiError
{
}
/* 400 — no registered, active webhook endpoint matched the request. */
class ReceivifyNoTargetError extends ReceivifyApiError
{
}
/* 400 — a single-use confirmation token is invalid, expired or already spent. */
class ReceivifyInvalidTokenError extends ReceivifyApiError
{
}
/* 401 — missing, malformed, revoked or unknown API key / session cookie. */
class ReceivifyUnauthorizedError extends ReceivifyApiError
{
}
/* 401 — an inbound provider webhook failed HMAC verification. */
class ReceivifyBadSignatureError extends ReceivifyApiError
{
}
/* 403 — self-serve signup is turned off on this deployment. */
class ReceivifySignupDisabledError extends ReceivifyApiError
{
}
/* 404 — no such resource, or it does not belong to the caller. */
class ReceivifyNotFoundError extends ReceivifyApiError
{
}
/* 409 — a resource with that unique identity already exists. */
class ReceivifyAlreadyExistsError extends ReceivifyApiError
{
}
/* 409 — the feature being enabled is already on. */
class ReceivifyAlreadyEnabledError extends ReceivifyApiError
{
}
/* 409 — the resource exists but its state forbids this action. */
class ReceivifyNotAllowedError extends ReceivifyApiError
{
}
/* 500 — an unhandled server error. Safe to retry. */
class ReceivifyInternalError extends ReceivifyApiError
{
}
/* 502 — a node or payment provider we depend on failed. Retryable. */
class ReceivifyUpstreamError extends ReceivifyApiError
{
}
/* 503 — no fresh FX rate is available to price the request. Retryable. */
class ReceivifyRateUnavailableError extends ReceivifyApiError
{
}

/** 429 — back off using `Retry-After` or `X-RateLimit-Reset`. */
class ReceivifyRateLimitedError extends ReceivifyApiError
{
    /** Seconds to wait, from `Retry-After`. `null` when the header was absent. */
    public function getRetryAfter(): ?int
    {
        $h = $this->responseHeaders;
        if (isset($h['retry-after']) && is_numeric($h['retry-after'])) {
            return (int) $h['retry-after'];
        }
        return null;
    }
}

/**
 * One page of a list endpoint: `{ data, has_more, next_cursor }`.
 *
 * `has_more` is a fact the server computed by reading `limit + 1` rows — never
 * infer it from `count($data) === $limit`.
 */
class ReceivifyList implements IteratorAggregate, Countable
{
    /** @var array<int,array> the page, newest first */
    public $data = [];
    /** @var bool */
    public $has_more = false;
    /** @var string|null pass back as `cursor` to fetch the next page */
    public $next_cursor = null;
    /** @var array the decoded envelope exactly as it arrived */
    public $raw = [];

    /** @param mixed $decoded */
    public static function fromResponse($decoded): ReceivifyList
    {
        $list = new self();
        if (!is_array($decoded)) {
            return $list;
        }
        $list->raw = $decoded;
        $list->data = isset($decoded['data']) && is_array($decoded['data']) ? array_values($decoded['data']) : [];
        $list->has_more = !empty($decoded['has_more']);
        $cursor = isset($decoded['next_cursor']) ? $decoded['next_cursor'] : null;
        $list->next_cursor = (is_string($cursor) && $cursor !== '') ? $cursor : null;
        return $list;
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->data);
    }

    public function count(): int
    {
        return count($this->data);
    }

    /** First item, or null on an empty page. */
    public function first(): ?array
    {
        return isset($this->data[0]) && is_array($this->data[0]) ? $this->data[0] : null;
    }
}

/* ----------------------------------------------------------- payout gate */

/**
 * Which assets can be invoiced right now because a payout address is active
 * for them (`payout_ready` in the authenticated GET /api/v1/assets), with the
 * cache policy every cart plugin shares:
 *
 *   - fresh for 5 minutes (FRESH), then re-read;
 *   - if Receivify is unreachable, the last known answer is kept for up to an
 *     hour (STALE_MAX); after that NOTHING is ready (fail safe: a coin is never
 *     offered on a guess);
 *   - a server that does not report `payout_ready` yet means "no gating" (null).
 *
 * Storage is yours: $load returns the saved state array (or null), $save
 * stores it. Keep it out of any public directory; it holds no secrets.
 */
class ReceivifyPayoutGate
{
    const FRESH = 300;
    const STALE_MAX = 3600;
    const HIDDEN_MAX = 900;   // Fee Guard: a hidden-pairs answer older than 15 minutes is ignored

    /** @var Receivify */
    private $client;
    /** @var callable */
    private $load;
    /** @var callable */
    private $save;

    public function __construct(Receivify $client, callable $load, callable $save)
    {
        $this->client = $client;
        $this->load = $load;
        $this->save = $save;
    }

    /**
     * Lowercase asset symbols that are payout-ready, or null when the server
     * does not report readiness (offer everything, as before).
     *
     * @return string[]|null
     */
    public function readySymbols(bool $force = false): ?array
    {
        $now = time();
        $state = call_user_func($this->load);
        $state = is_array($state) ? $state : null;
        if (!$force && $state && isset($state['checked_at']) && $now - (int) $state['checked_at'] < self::FRESH) {
            return self::decide($state, $now);
        }
        try {
            $ready = null;
            $list = $this->client->listAccountAssets();
            foreach ($list->data as $a) {
                if (!is_array($a) || !array_key_exists('payout_ready', $a)) {
                    continue;
                }
                if ($ready === null) {
                    $ready = [];
                }
                if ($a['payout_ready'] === true && !empty($a['symbol'])) {
                    $ready[] = strtolower((string) $a['symbol']);
                }
            }
            // Fee Guard (opt-in, server side): the pair ids the merchant's customers are not offered right now.
            $hidden = [];
            if (isset($list->raw['fee_guard']['hidden']) && is_array($list->raw['fee_guard']['hidden'])) {
                foreach ($list->raw['fee_guard']['hidden'] as $id) {
                    if (is_string($id) && $id !== '') {
                        $hidden[] = strtolower($id);
                    }
                }
            }
            $state = ['fetched_at' => $now, 'checked_at' => $now, 'ready' => $ready, 'hidden' => $hidden];
        } catch (ReceivifyException $e) {
            $state = $state ?: ['fetched_at' => 0, 'ready' => []];
            $state['checked_at'] = $now;   // retry after FRESH, not on every page view
        }
        call_user_func($this->save, $state);
        return self::decide($state, $now);
    }

    /**
     * Fee Guard: lowercase pair ids (the tickers a store ticks, e.g. `usdt_tron`) hidden from this merchant's
     * customers right now because their network fee is unusually high. `[]` when the server reports none,
     * when it does not know Fee Guard, when the state was never read, or when it is older than HIDDEN_MAX
     * (fail open: a stale answer never hides a coin).
     *
     * @return string[]
     */
    public function hiddenPairs(): array
    {
        $state = call_user_func($this->load);
        if (!is_array($state) || empty($state['fetched_at']) || !isset($state['hidden']) || !is_array($state['hidden'])) {
            return [];
        }
        if (time() - (int) $state['fetched_at'] > self::HIDDEN_MAX) {
            return [];
        }
        return array_values(array_map('strval', $state['hidden']));
    }

    /** Forget the freshness (e.g. after a `payout_address_missing` refusal): the next call re-reads. */
    public function invalidate(): void
    {
        $state = call_user_func($this->load);
        if (is_array($state)) {
            $state['checked_at'] = 0;
            call_user_func($this->save, $state);
        }
    }

    /** Is this asset symbol payout-ready (or is readiness not reported)? */
    public function isReady(string $symbol, bool $force = false): bool
    {
        $ready = $this->readySymbols($force);
        return $ready === null || in_array(strtolower($symbol), $ready, true);
    }

    private static function decide(array $state, int $now): ?array
    {
        $fetched = isset($state['fetched_at']) ? (int) $state['fetched_at'] : 0;
        if ($fetched === 0 || $now - $fetched > self::STALE_MAX) {
            return [];   // never read, or unreachable for over an hour: offer nothing
        }
        return array_key_exists('ready', $state) && is_array($state['ready']) ? array_values(array_map('strval', $state['ready'])) : null;
    }
}

/* ------------------------------------------------------------------ client */

class Receivify
{
    const VERSION = '2.3.2';

    /** Default replay window for webhook timestamps, in seconds. */
    const DEFAULT_TOLERANCE_SECONDS = 300;

    /* Event names — the frozen `EventName` enum. Receivers MUST ignore unknown ones. */
    const EVENT_INVOICE_CONFIRMING = 'invoice.confirming';
    const EVENT_INVOICE_PARTIAL = 'invoice.partial';
    const EVENT_INVOICE_PAID = 'invoice.paid';
    const EVENT_INVOICE_SWEPT = 'invoice.swept';
    const EVENT_INVOICE_EXPIRED = 'invoice.expired';
    const EVENT_INVOICE_PARTIAL_EXPIRED = 'invoice.partial_expired';
    /** A part payment was forwarded; the invoice is NOT paid. */
    const EVENT_INVOICE_PARTIAL_FORWARDED = 'invoice.partial_forwarded';
    const EVENT_INVOICE_CANCELLED = 'invoice.cancelled';
    const EVENT_INVOICE_FAILED = 'invoice.failed';
    const EVENT_SWEEP_SENT = 'sweep.sent';
    const EVENT_FORWARD_DETECTED = 'forward.detected';
    const EVENT_FORWARD_CONFIRMED = 'forward.confirmed';
    const EVENT_FORWARD_DEFERRED = 'forward.deferred';
    const EVENT_FORWARD_SENT = 'forward.sent';
    const EVENT_FORWARD_REVERSED = 'forward.reversed';
    const EVENT_FORWARD_FAILED = 'forward.failed';
    const EVENT_TEST = 'test';

    /** @var string */
    private $apiUrl;
    /** @var string */
    private $apiKey;
    /** @var array<int,string> current secret first, previous secret second */
    private $webhookSecrets = [];
    /** @var int */
    private $timeout = 30;
    /** @var int */
    private $connectTimeout = 10;
    /** @var int how many times a SAFE request is retried after the first attempt */
    private $maxRetries = 2;
    /** @var float upper bound on any single backoff sleep, in seconds */
    private $maxRetryDelay = 20.0;
    /** @var int */
    private $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS;
    /** @var callable|null injected HTTP layer; tests use this to stay offline */
    private $transport = null;
    /** @var string */
    private $userAgent;

    /**
     * @param string       $apiUrl Base URL of your Receivify instance, e.g. https://receivify.io
     * @param string       $apiKey `rcv_live_…`. Server-side only — never ship it to a browser.
     * @param string|array $opts   For backwards compatibility this may be a single webhook
     *                             secret string, or a list of secret strings. Preferred form is
     *                             an options array:
     *                               webhook_secrets    string[] current first, then previous
     *                               webhook_secret     string   shorthand for a one-element list
     *                               timeout            int      seconds, default 30
     *                               connect_timeout    int      seconds, default 10
     *                               max_retries        int      default 2 (safe requests only)
     *                               tolerance_seconds  int      webhook replay window, default 300
     *                               user_agent         string   appended to `receivify-php/<ver>`
     *                               transport          callable inject the HTTP layer
     */
    public function __construct(string $apiUrl, string $apiKey = '', $opts = [])
    {
        $this->apiUrl = rtrim($apiUrl, '/');
        $this->apiKey = $apiKey;
        $this->userAgent = 'receivify-php/' . self::VERSION;

        if (is_string($opts)) {
            $opts = ['webhook_secret' => $opts];
        } elseif (is_array($opts) && $opts !== [] && array_keys($opts) === range(0, count($opts) - 1)) {
            $opts = ['webhook_secrets' => $opts];
        } elseif (!is_array($opts)) {
            $opts = [];
        }

        $secrets = [];
        if (isset($opts['webhook_secrets'])) {
            $secrets = array_merge($secrets, self::normaliseSecrets($opts['webhook_secrets']));
        }
        if (isset($opts['webhook_secret'])) {
            $secrets = array_merge($secrets, self::normaliseSecrets($opts['webhook_secret']));
        }
        $this->webhookSecrets = self::normaliseSecrets($secrets);

        if (isset($opts['timeout'])) {
            $this->timeout = max(1, (int) $opts['timeout']);
        }
        if (isset($opts['connect_timeout'])) {
            $this->connectTimeout = max(1, (int) $opts['connect_timeout']);
        }
        if (isset($opts['max_retries'])) {
            $this->maxRetries = max(0, (int) $opts['max_retries']);
        }
        if (isset($opts['max_retry_delay'])) {
            $this->maxRetryDelay = max(0.0, (float) $opts['max_retry_delay']);
        }
        if (isset($opts['tolerance_seconds'])) {
            $this->toleranceSeconds = max(0, (int) $opts['tolerance_seconds']);
        }
        if (!empty($opts['user_agent'])) {
            $this->userAgent .= ' ' . trim((string) $opts['user_agent']);
        }
        if (isset($opts['transport']) && is_callable($opts['transport'])) {
            $this->transport = $opts['transport'];
        }
    }

    /**
     * Replace the HTTP layer. The callable receives
     * `['method','url','headers'=>[name=>value],'body'=>?string,'timeout'=>int]`
     * and must return `['status'=>int,'headers'=>[lowercase-name=>value],'body'=>string]`.
     * Used by the offline test suite; also handy for platforms with their own
     * HTTP stack (WordPress `wp_remote_request`, Magento's `Curl` client, …).
     */
    public function setTransport(?callable $transport): self
    {
        $this->transport = $transport;
        return $this;
    }

    /** Replace the secret list at runtime, e.g. straight after a rotation. */
    public function setWebhookSecrets($secrets): self
    {
        $this->webhookSecrets = self::normaliseSecrets($secrets);
        return $this;
    }

    /** @return array<int,string> */
    public function getWebhookSecrets(): array
    {
        return $this->webhookSecrets;
    }

    /** Keeps the API key out of `var_dump()` / stack traces. */
    public function __debugInfo(): array
    {
        return [
            'apiUrl' => $this->apiUrl,
            'apiKey' => $this->apiKey === '' ? '' : '***redacted***',
            'webhookSecrets' => count($this->webhookSecrets) . ' configured',
            'timeout' => $this->timeout,
        ];
    }

    /* -------------------------------------------------------------- invoices */

    /**
     * Create an invoice. Always 201, including on both replay channels — an
     * `Idempotency-Key` replay and a `reference` this merchant has already used
     * both return the EXISTING invoice rather than minting a second one.
     *
     * Preferred form:
     *   $rcv->createInvoice([
     *     'amount_fiat'  => '25.00',       // decimal string; prefer a string over a float
     *     'currency'     => 'USD',
     *     'asset'        => 'btc',
     *     'reference'    => (string) $orderId,
     *     'callback_url' => 'https://store.example/receivify-webhook',
     *     // optional: where the hosted checkout sends the payer back to (https only)
     *     'return_url'   => 'https://store.example/order/' . $orderId . '/thanks',
     *     'cancel_url'   => 'https://store.example/cart',
     *     // optional: seconds the hosted paid screen waits before returning to return_url
     *     // (0-30, default 3; 0 = show only a "Back to store" button)
     *     'return_redirect_seconds' => 3,
     *     'metadata'     => ['order_id' => $orderId],
     *     // optional: true = payer covers the commission; omit to use the account default
     *     'add_fee_ontop' => true,
     *   ], ['idempotency_key' => 'order-' . $orderId]);
     *
     * Legacy form (kept working): createInvoice($amountFiat, $currency, $opts).
     *
     * Exactly one amount field is required; they are tried `amount_fiat` (+
     * `currency`), `amount`, `amount_sats`, `amount_btc` and the first present
     * one wins.
     *
     * @param array|float|int|string $params
     * @param string|array|null      $currency legacy positional form only; when `$params` is an
     *                                         array this may be the options array instead
     * @param array                  $opts     idempotency_key
     */
    public function createInvoice($params, $currency = null, array $opts = []): array
    {
        if (is_array($params) && is_array($currency)) {
            // createInvoice([...], ['idempotency_key' => …]) — the natural call.
            $opts = $currency;
            $currency = null;
        }
        if (!is_array($params)) {
            $legacy = $opts;
            $opts = [];
            if (isset($legacy['idempotency_key'])) {
                $opts['idempotency_key'] = $legacy['idempotency_key'];
                unset($legacy['idempotency_key']);
            }
            $params = array_merge($legacy, [
                'amount_fiat' => $params,
                'currency' => $currency === null ? 'USD' : strtoupper((string) $currency),
            ]);
            if (!isset($params['asset'])) {
                $params['asset'] = 'btc';
            }
        }

        $idempotencyKey = self::takeIdempotencyKey($params, $opts);
        $body = self::pick($params, [
            'asset', 'chain', 'amount_fiat', 'currency', 'amount',
            'amount_sats', 'amount_btc', 'reference', 'callback_url', 'metadata',
            'add_fee_ontop', 'customer_email', 'notify', 'return_url', 'cancel_url', 'return_redirect_seconds',
        ]);

        if (isset($body['notify']) && !is_bool($body['notify'])) {
            throw new ReceivifyException('Receivify createInvoice: `notify` must be a bool.');
        }

        // The API accepts ONLY a real JSON boolean here (a string is 400 bad_request),
        // and omitting it is not the same as false: omitted defers to the account default.
        if (isset($body['add_fee_ontop']) && !is_bool($body['add_fee_ontop'])) {
            throw new ReceivifyException('Receivify createInvoice: `add_fee_ontop` must be a bool.');
        }

        // A whole number of seconds, sent as a JSON integer and clamped to 0-30
        // (the API refuses anything else with 400 bad_request).
        if (array_key_exists('return_redirect_seconds', $body)) {
            $body['return_redirect_seconds'] = self::redirectSeconds($body['return_redirect_seconds']);
        }

        if (isset($body['currency'])) {
            $body['currency'] = strtoupper((string) $body['currency']);
        }
        foreach (['amount_fiat', 'amount', 'amount_sats', 'amount_btc'] as $k) {
            if (isset($body[$k])) {
                $body[$k] = self::numberToString($body[$k]);
            }
        }
        if (isset($body['reference'])) {
            $body['reference'] = (string) $body['reference'];
        }

        $res = $this->send('POST', '/api/v1/invoices', [
            'json' => $body,
            'idempotency_key' => $idempotencyKey,
        ]);
        return $this->decodeObject($res);
    }

    /**
     * `return_redirect_seconds` as an int in 0-30. Accepts an int or a string of
     * digits; anything else (a float, "3s", an array, null) is a caller error.
     *
     * @param mixed $value
     */
    public static function redirectSeconds($value): int
    {
        if (is_string($value) && preg_match('/^\d{1,6}$/', trim($value))) {
            $value = (int) trim($value);
        }
        if (!is_int($value)) {
            throw new ReceivifyException('Receivify createInvoice: `return_redirect_seconds` must be a whole number from 0 to 30.');
        }
        return max(0, min(30, $value));
    }

    /**
     * The authoritative current state of an invoice. Poll this rather than
     * trusting a webhook replay, which re-sends a frozen snapshot of the moment
     * the event happened.
     */
    public function getInvoice(string $id): array
    {
        $res = $this->send('GET', '/api/v1/invoices/' . rawurlencode($id));
        return $this->decodeObject($res);
    }

    /**
     * One page of invoices, newest first.
     *
     * @param array $params limit (1..200), cursor, status
     */
    public function listInvoices(array $params = []): ReceivifyList
    {
        $res = $this->send('GET', '/api/v1/invoices', [
            'query' => self::pick($params, ['limit', 'cursor', 'status']),
        ]);
        return ReceivifyList::fromResponse($this->decodeObject($res));
    }

    /**
     * Every invoice, following `next_cursor` until `has_more` is false.
     *
     *   foreach ($rcv->autoPagingInvoices(['status' => 'paid']) as $invoice) { … }
     *
     * @return Generator<int,array>
     */
    public function autoPagingInvoices(array $params = []): Generator
    {
        return $this->autoPage([$this, 'listInvoices'], $params);
    }

    /**
     * Cancel a pending, unpaid invoice. NOT idempotent — a second call on an
     * already-cancelled invoice throws `ReceivifyNotAllowedError` (409). A
     * payment that lands mid-request wins, and the cancel fails.
     */
    public function cancelInvoice(string $id): array
    {
        $res = $this->send('POST', '/api/v1/invoices/' . rawurlencode($id) . '/cancel', [
            'retryable' => false,
        ]);
        return $this->decodeObject($res);
    }

    /**
     * Bulk-cancel. Naturally idempotent: the filter only matches pending, unpaid
     * invoices of yours, so a stray or already-paid id is skipped. Compare
     * `requested` with `cancelled` to see how many were eligible.
     *
     * @param array<int,string> $ids max 500
     */
    public function bulkCancelInvoices(array $ids): array
    {
        $res = $this->send('POST', '/api/v1/invoices/bulk', [
            'json' => ['ids' => array_values($ids), 'action' => 'cancel'],
            'retryable' => false,
        ]);
        return $this->decodeObject($res);
    }

    /**
     * Public invoice status — no API key, a deliberately narrow projection (no
     * reference, metadata or asset). Safe to poll from a thank-you page.
     * Server-side code should prefer `getInvoice()`.
     */
    public function getPublicInvoice(string $id): array
    {
        $res = $this->send('GET', '/api/public/invoices/' . rawurlencode($id), ['auth' => false]);
        return $this->decodeObject($res);
    }

    /* ------------------------------------------------------------ forwarding */

    /**
     * Create (or return) a forwarding address — a standing deposit address that
     * sweeps to `destination`.
     *
     * Deterministic: the identity is `(merchant, asset, destination, callback)`,
     * so repeating the call returns the same address (200) instead of burning a
     * second HD index (201). Single-session tickers (ltc, doge, bch, xmr,
     * zec) are never deduped and always mint a fresh, expiring address.
     *
     * @param array $params ticker (aliases coin/currency/asset), destination
     *                      (address/to/payout_address), callback (callback_url/
     *                      webhook/webhook_url/url), confirmations (confs), metadata
     * @param array $opts   idempotency_key
     */
    public function createAddress(array $params, array $opts = []): array
    {
        $idempotencyKey = self::takeIdempotencyKey($params, $opts);

        $body = [];
        $ticker = self::firstOf($params, ['ticker', 'coin', 'currency', 'asset']);
        $destination = self::firstOf($params, ['destination', 'address', 'to', 'payout_address']);
        $callback = self::firstOf($params, ['callback', 'callback_url', 'webhook', 'webhook_url', 'url']);
        $confirmations = self::firstOf($params, ['confirmations', 'confs']);

        if ($ticker === null || trim((string) $ticker) === '') {
            throw new ReceivifyException('Receivify createAddress: `ticker` is required.');
        }
        if ($destination === null || trim((string) $destination) === '') {
            throw new ReceivifyException('Receivify createAddress: `destination` is required.');
        }

        $body['ticker'] = strtolower(trim((string) $ticker));
        $body['destination'] = trim((string) $destination);
        if ($callback !== null && $callback !== '') {
            $body['callback'] = (string) $callback;
        }
        if ($confirmations !== null && $confirmations !== '') {
            $body['confirmations'] = (int) $confirmations;
        }
        if (isset($params['metadata'])) {
            $body['metadata'] = $params['metadata'];
        }

        $res = $this->send('POST', '/api/v1/address', [
            'json' => $body,
            'idempotency_key' => $idempotencyKey,
        ]);
        return $this->decodeObject($res);
    }

    /**
     * A forwarding address with its payment and callback log. `payments` is
     * capped at 200 and `callbacks` at 50 — `payments_has_more` /
     * `callbacks_has_more` say when the view is truncated. Neither is paginated.
     */
    public function getAddress(string $id): array
    {
        $res = $this->send('GET', '/api/v1/address/' . rawurlencode($id));
        return $this->decodeObject($res);
    }

    /**
     * One page of forwarding addresses, newest first. Items are the plain
     * `Forward` shape — without the `payments` / `callbacks` detail arrays.
     *
     * @param array $params limit, cursor, status (active|paused|disabled|expired), ticker
     */
    public function listAddresses(array $params = []): ReceivifyList
    {
        $res = $this->send('GET', '/api/v1/address', [
            'query' => self::pick($params, ['limit', 'cursor', 'status', 'ticker']),
        ]);
        return ReceivifyList::fromResponse($this->decodeObject($res));
    }

    /** @return Generator<int,array> */
    public function autoPagingAddresses(array $params = []): Generator
    {
        return $this->autoPage([$this, 'listAddresses'], $params);
    }

    /**
     * The merchant kill switch. Only `status` (`active` <-> `paused`) and
     * `callback_url` are mutable.
     *
     * `destination` and `ticker` are IMMUTABLE — repointing a live deposit
     * address is exactly what a leaked key would be used for — and the API
     * refuses the WHOLE patch with 409 if one is present. This SDK fails fast
     * with a `ReceivifyException` before the request is sent.
     *
     * @param array $params status, callback_url (aliases callback/webhook/webhook_url/url)
     */
    public function updateAddress(string $id, array $params): array
    {
        $immutable = ['destination', 'address', 'to', 'payout_address', 'ticker', 'coin', 'currency', 'asset', 'chain', 'provider'];
        foreach ($immutable as $field) {
            if (array_key_exists($field, $params)) {
                throw new ReceivifyException(
                    'Receivify updateAddress: `' . $field . '` is immutable. Only `status` and '
                    . '`callback_url` can be changed; create a new forward instead.'
                );
            }
        }

        $body = [];
        if (array_key_exists('status', $params)) {
            $status = strtolower(trim((string) $params['status']));
            if (!in_array($status, ['active', 'paused'], true)) {
                throw new ReceivifyException(
                    'Receivify updateAddress: `status` must be "active" or "paused". '
                    . 'Use disableAddress() for a soft delete; `expired` is set by the system.'
                );
            }
            $body['status'] = $status;
        }
        $callback = self::firstOf($params, ['callback_url', 'callback', 'webhook', 'webhook_url', 'url'], true);
        if ($callback !== self::MISSING) {
            $body['callback_url'] = ($callback === null || $callback === '') ? null : (string) $callback;
        }
        if ($body === []) {
            throw new ReceivifyException('Receivify updateAddress: nothing to update — pass `status` and/or `callback_url`.');
        }

        $res = $this->send('PATCH', '/api/v1/address/' . rawurlencode($id), [
            'json' => $body,
            'retryable' => false,
        ]);
        return $this->decodeObject($res);
    }

    /** Kill switch: stop crediting NEW deposits. Money already credited still forwards. */
    public function pauseAddress(string $id): array
    {
        return $this->updateAddress($id, ['status' => 'paused']);
    }

    /** Undo a pause. */
    public function resumeAddress(string $id): array
    {
        return $this->updateAddress($id, ['status' => 'active']);
    }

    /**
     * Soft delete — sets `status: "disabled"`. The row is never removed, because
     * money can still arrive at a deposit address after you stop using it and a
     * deleted row would make it unattributable. Idempotent.
     */
    public function disableAddress(string $id): array
    {
        $res = $this->send('DELETE', '/api/v1/address/' . rawurlencode($id));
        return $this->decodeObject($res);
    }

    /* ------------------------------------------------------------- catalogue */

    /**
     * Every `(asset, chain)` pair this deployment offers for forwarding. Public,
     * and a finite catalogue returned as ONE page — `has_more` is always false.
     */
    public function listTickers(): ReceivifyList
    {
        $res = $this->send('GET', '/api/v1/tickers', ['auth' => false]);
        return ReceivifyList::fromResponse($this->decodeObject($res));
    }

    /**
     * The coins currently enabled for invoicing. Public. DISPLAY metadata: `min`
     * may be the literal word "network" and `network_fee` is English prose —
     * neither can be parsed as a number.
     */
    public function listAssets(): ReceivifyList
    {
        $res = $this->send('GET', '/api/v1/assets', ['auth' => false]);
        return ReceivifyList::fromResponse($this->decodeObject($res));
    }

    /**
     * The same list, authenticated, so each asset also carries this account's
     * `payout_ready` (true = a payout address is active for it; invoice create
     * refuses the others with 409 `payout_address_missing`).
     */
    public function listAccountAssets(): ReceivifyList
    {
        $res = $this->send('GET', '/api/v1/assets');
        return ReceivifyList::fromResponse($this->decodeObject($res));
    }

    /**
     * Payout addresses per network, read-only: `{ data: [{ network, assets,
     * status: set|missing|pending_change, address_masked, pending_activates_at }],
     * dashboard_url }`. Payout addresses can only be CHANGED in the Receivify
     * dashboard, never with an API key: a key lives on a store server and must
     * not be able to redirect funds.
     */
    public function getPayoutStatus(): array
    {
        return $this->decodeObject($this->send('GET', '/api/v1/payout-status'));
    }

    /* ----------------------------------------------------------- payment links */

    /**
     * Create a payment link (`POST /api/v1/payment-links`). Price it in fiat
     * (`amount_fiat` + `currency`), in BTC (`amount_btc`), in a fixed coin
     * amount (`amount_crypto` + `asset`/`chain`), or omit the amount for an
     * open-amount link. Pass `idempotency_key` in `$opts` to make a retry safe.
     *
     * @param array $params title, amount_fiat, currency, amount_btc, amount_crypto, asset, chain, pairs, pricing, callback_url
     */
    public function createPaymentLink(array $params = [], array $opts = []): array
    {
        $idempotencyKey = self::takeIdempotencyKey($params, $opts);
        $body = self::pick($params, [
            'title', 'amount_fiat', 'currency', 'amount_btc', 'amount_crypto',
            'asset', 'chain', 'pairs', 'pricing', 'callback_url',
        ]);
        $res = $this->send('POST', '/api/v1/payment-links', [
            'json' => $body === [] ? new stdClass() : $body,
            'idempotency_key' => $idempotencyKey,
        ]);
        return $this->decodeObject($res);
    }

    /** One payment link by id (`GET /api/v1/payment-links/{id}`). */
    public function getPaymentLink(string $id): array
    {
        return $this->decodeObject($this->send('GET', '/api/v1/payment-links/' . rawurlencode($id)));
    }

    /**
     * One page of payment links, newest first.
     *
     * @param array $params limit, cursor, active (a real boolean)
     */
    public function listPaymentLinks(array $params = []): ReceivifyList
    {
        $query = self::pick($params, ['limit', 'cursor', 'active']);
        if (array_key_exists('active', $query)) {
            $query['active'] = $query['active'] ? 'true' : 'false';
        }
        $res = $this->send('GET', '/api/v1/payment-links', ['query' => $query]);
        return ReceivifyList::fromResponse($this->decodeObject($res));
    }

    /**
     * Every payment link, following `next_cursor` until `has_more` is false.
     *
     * @return Generator<int,array>
     */
    public function autoPagingPaymentLinks(array $params = []): Generator
    {
        return $this->autoPage([$this, 'listPaymentLinks'], $params);
    }

    /** Deactivate a payment link (`DELETE /api/v1/payment-links/{id}`). Its existing invoices are unaffected. */
    public function deactivatePaymentLink(string $id): array
    {
        $res = $this->send('DELETE', '/api/v1/payment-links/' . rawurlencode($id), ['retryable' => false]);
        return $this->decodeObject($res);
    }

    /* --------------------------------------------------------------- account */

    /**
     * What the account has unlocked plus live account health
     * (`GET /api/v1/account`). Cached by the server for about a minute per key.
     */
    public function getAccount(): array
    {
        return $this->decodeObject($this->send('GET', '/api/v1/account'));
    }

    /* -------------------------------------------------------------- webhooks */

    /**
     * Rotation metadata for the webhook signing secret — no secret material.
     * `prev_active` is the live answer to "should my receiver still be trying
     * the old secret?".
     */
    public function getWebhookSecretState(): array
    {
        $res = $this->send('GET', '/api/v1/webhooks/secret');
        return $this->decodeObject($res);
    }

    /**
     * Mint a new signing secret. The current one moves to the previous slot with
     * a grace window (24h by default) and the new secret is returned ONCE — it is
     * never readable again.
     *
     * Receivify keeps SIGNING with the current secret only; the grace window is
     * an instruction to your receiver. Until `prev_expires_at`, verify against
     * BOTH — which is exactly why `verifyWebhook()` takes a list:
     *
     *   $r = $rcv->rotateWebhookSecret(['idempotency_key' => 'rotate-2026-08']);
     *   if ($r['secret'] !== null) {           // null on an Idempotency-Key replay
     *       store_secrets([$r['secret'], $old]);
     *   }
     *
     * @param array $opts idempotency_key
     */
    public function rotateWebhookSecret(array $opts = []): array
    {
        $params = [];
        $idempotencyKey = self::takeIdempotencyKey($params, $opts);
        $res = $this->send('POST', '/api/v1/webhooks/secret/rotate', [
            'idempotency_key' => $idempotencyKey,
            'retryable' => $idempotencyKey !== '',
        ]);
        return $this->decodeObject($res);
    }

    /**
     * Verify a signed webhook.
     *
     *   X-Receivify-Signature: t=<unix seconds>,v1=<hex>
     *   v1 = HMAC-SHA256(secret, "<t>.<rawBody>")
     *
     * `$rawBody` MUST be the raw request bytes — `file_get_contents('php://input')`
     * — never `json_encode(json_decode($body))`. Re-encoding changes key order,
     * spacing and escaping and the HMAC will not match.
     *
     * @param string            $rawBody
     * @param string            $signatureHeader
     * @param string|array|null $secrets          a list (current, previous) or a single
     *                                            string; null uses the configured list
     * @param int|null          $toleranceSeconds replay window, default 300; 0 disables
     */
    public function verifyWebhook(string $rawBody, string $signatureHeader, $secrets = null, ?int $toleranceSeconds = null): bool
    {
        $list = self::normaliseSecrets($secrets === null ? $this->webhookSecrets : $secrets);
        if ($list === []) {
            return false;
        }
        $parsed = self::parseSignatureHeader($signatureHeader);
        if ($parsed === null) {
            return false;
        }

        $tolerance = $toleranceSeconds === null ? $this->toleranceSeconds : max(0, (int) $toleranceSeconds);
        if ($tolerance > 0) {
            $skew = time() - $parsed['timestamp'];
            if ($skew > $tolerance || $skew < -$tolerance) {
                return false;
            }
        }

        $signed = $parsed['t'] . '.' . $rawBody;
        $ok = false;
        foreach ($list as $secret) {
            $expected = hash_hmac('sha256', $signed, $secret);
            foreach ($parsed['signatures'] as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    $ok = true;
                }
            }
        }
        return $ok;
    }

    /**
     * Verify AND decode. Returns the envelope:
     *
     *   [ 'event'      => 'invoice.paid',            // switch on this
     *     'sequence'   => 12,                        // dedupe on (event, sequence)
     *     'created_at' => '2026-08-24T12:05:00.000Z',
     *     'data'       => [ … the resource … ] ]
     *
     * `data` is the invoice projection for `invoice.*`, `sweep.sent` and `test`,
     * and the forward payment for `forward.*`.
     *
     * @throws ReceivifySignatureVerificationError when the signature or timestamp fails
     * @throws ReceivifyException                  when the body is not a JSON envelope
     */
    public function parseWebhook(string $rawBody, string $signatureHeader, $secrets = null, ?int $toleranceSeconds = null): array
    {
        if (!$this->verifyWebhook($rawBody, $signatureHeader, $secrets, $toleranceSeconds)) {
            throw new ReceivifySignatureVerificationError(
                'Receivify webhook signature verification failed. Check that you passed the RAW '
                . 'request body, that the secret list is current (a rotation keeps the previous '
                . 'secret valid for its grace window), and that the server clock is not skewed.'
            );
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event) || !isset($event['event']) || !is_string($event['event'])) {
            throw new ReceivifyException('Receivify webhook body is not a valid event envelope.');
        }
        if (!isset($event['data']) || !is_array($event['data'])) {
            $event['data'] = [];
        }
        $event['sequence'] = isset($event['sequence']) ? (int) $event['sequence'] : 0;
        return $event;
    }

    /**
     * Read + verify the CURRENT request's webhook. Returns the envelope, or null
     * when the signature does not verify (so a caller can answer 401 without
     * catching anything).
     *
     * Reads `php://input` and `HTTP_X_RECEIVIFY_SIGNATURE` unless you pass them.
     */
    public function readWebhook(?string $rawBody = null, ?string $signatureHeader = null, $secrets = null, ?int $toleranceSeconds = null): ?array
    {
        if ($rawBody === null) {
            $rawBody = (string) file_get_contents('php://input');
        }
        if ($signatureHeader === null) {
            $signatureHeader = isset($_SERVER['HTTP_X_RECEIVIFY_SIGNATURE'])
                ? (string) $_SERVER['HTTP_X_RECEIVIFY_SIGNATURE']
                : '';
        }
        try {
            return $this->parseWebhook($rawBody, $signatureHeader, $secrets, $toleranceSeconds);
        } catch (ReceivifyException $e) {
            return null;
        }
    }

    /* ------------------------------------------------- webhook static helpers */

    /** The event name, or `''`. Always keep a default branch: names are additive. */
    public static function eventName(array $event): string
    {
        return isset($event['event']) && is_string($event['event']) ? $event['event'] : '';
    }

    /** The `data` object carried by the envelope. */
    public static function webhookData(array $event): array
    {
        return isset($event['data']) && is_array($event['data']) ? $event['data'] : [];
    }

    /**
     * Delivery is at-least-once and can arrive out of order. `sequence` is a
     * globally monotonic counter allocated at enqueue time — it is NOT per
     * resource, so consecutive events for one invoice are not consecutive
     * numbers. Use `(event, sequence)` to de-duplicate.
     */
    public static function webhookSequence(array $event): int
    {
        return isset($event['sequence']) ? (int) $event['sequence'] : 0;
    }

    /**
     * The de-duplication key for one delivery: `"<event>:<sequence>"`. There is
     * no separate event id. Store this and drop a repeat.
     */
    public static function dedupeKey(array $event): string
    {
        return self::eventName($event) . ':' . self::webhookSequence($event);
    }

    /* ------------------------------------------------- shop order references */

    /**
     * A random per-install token for {@see orderReference()}. Generate it ONCE
     * per store install, persist it, and never change it: invoices created
     * under the old token would stop matching their orders.
     */
    public static function newStoreToken(): string
    {
        return bin2hex(random_bytes(5));
    }

    /**
     * The invoice `reference` for a shop order: `<platform>-<storeToken>-<orderId>`.
     *
     * `reference` de-duplicates per MERCHANT, not per shop. A bare order id
     * ("11") collides as soon as two shops share one Receivify account, or a
     * reinstalled shop restarts its order numbers. The server then either
     * replays the other order's invoice or refuses with `409 already_exists`.
     * The per-install token makes the reference unique to this shop.
     *
     * @param string $platform   short shop code, e.g. `wc`, `m2`, `ps`, `oc`
     * @param string $storeToken from {@see newStoreToken()}, persisted per install
     */
    public static function orderReference(string $platform, string $storeToken, string $orderId, int $attempt = 1): string
    {
        $ref = $platform . '-' . $storeToken . '-' . $orderId;
        // Attempt 1 keeps the original form, so orders already in flight still match.
        return $attempt > 1 ? $ref . '-a' . $attempt : $ref;
    }

    /**
     * Split a Receivify ticker (`usdt_tron`, `usdc_base`, `eth_arbitrum`, `btc`)
     * into the `asset` + `chain` pair POST /api/v1/invoices takes. A bare symbol
     * has no chain (the server uses its home chain: ethereum for USDT/USDC/ETH).
     *
     * @return array{asset:string,chain:?string}
     */
    public static function tickerToAssetChain(string $ticker): array
    {
        $ticker = strtolower(trim($ticker));
        $chains = ['ethereum', 'polygon', 'bsc', 'base', 'arbitrum', 'optimism', 'avalanche', 'linea', 'berachain', 'solana', 'tron'];
        $i = strrpos($ticker, '_');
        if ($i !== false && $i > 0 && in_array(substr($ticker, $i + 1), $chains, true)) {
            return ['asset' => substr($ticker, 0, $i), 'chain' => substr($ticker, $i + 1)];
        }
        return ['asset' => $ticker, 'chain' => null];
    }

    /**
     * Is this invoice still payable, or already being paid? `pending` past its
     * `expires_at` is dead even before the server's worker flips it;
     * `confirming` / `partial` stay live (money is on its way).
     */
    public static function invoiceIsLive(array $invoice): bool
    {
        $status = isset($invoice['status']) ? (string) $invoice['status'] : '';
        if (!in_array($status, ['pending', 'confirming', 'partial'], true)) {
            return false;
        }
        if ($status !== 'pending' || empty($invoice['expires_at'])) {
            return true;
        }
        $exp = strtotime((string) $invoice['expires_at']);
        return $exp === false || $exp > time();
    }

    /**
     * Create (or reuse) the invoice for a shop order, retry-safe.
     *
     * WHY. `reference` and `Idempotency-Key` both de-duplicate, and a repeat
     * returns the ORIGINAL invoice even after it expired. That makes a
     * double-click safe, but a customer retrying an order whose invoice expired
     * got the dead invoice back (or a 409 when the coin had changed).
     *
     * HOW. Walk the order's attempts: attempt n uses reference
     * `<platform>-<token>-<order>[-a<n>]` and an Idempotency-Key of that
     * reference plus a hash of the terms. If the server hands back an invoice
     * that is still live, that is the one (a double-click lands here). If it is
     * dead, or the reference is taken with other terms (409), try the next
     * attempt. Stateless: no attempt counter has to be stored by the shop.
     *
     * @param array $params createInvoice params WITHOUT reference (it is set here)
     * @return array the invoice, with `_attempt` added
     */
    public function createOrderInvoice(array $params, string $platform, string $storeToken, string $orderId, int $maxAttempts = 10): array
    {
        $terms = implode('|', [
            isset($params['amount_fiat']) ? (string) $params['amount_fiat'] : '',
            isset($params['currency']) ? (string) $params['currency'] : '',
            isset($params['asset']) ? (string) $params['asset'] : '',
            isset($params['chain']) ? (string) $params['chain'] : '',
        ]);
        $last = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $reference = self::orderReference($platform, $storeToken, $orderId, $attempt);
            $p = $params;
            $p['reference'] = $reference;
            $p['metadata'] = (isset($p['metadata']) && is_array($p['metadata']) ? $p['metadata'] : []) + ['attempt' => $attempt];
            try {
                $invoice = $this->createInvoice($p, [
                    'idempotency_key' => $reference . ':' . substr(hash('sha256', $terms), 0, 16),
                ]);
            } catch (ReceivifyApiError $e) {
                if ($e->getErrorCode() === 'already_exists') {
                    $last = $e;
                    continue;   // this attempt's reference belongs to other terms
                }
                throw $e;
            }
            if (self::invoiceIsLive($invoice)) {
                $invoice['_attempt'] = $attempt;
                return $invoice;
            }
            // Dead (expired / cancelled / failed / paid-out): the next attempt mints a fresh one.
        }
        throw $last ?: new ReceivifyException(
            'Receivify createOrderInvoice: no payable invoice after ' . $maxAttempts . ' attempts for order ' . $orderId . '.'
        );
    }

    /**
     * Map a webhook's `data.reference` back to THIS shop's order id.
     *
     * Returns null when the reference belongs to another shop, so a delivery
     * meant for a previous install can never touch an unrelated order here.
     * A bare reference with no `<platform>-<token>-` prefix is returned as-is
     * ONLY when `$acceptLegacy` is true. Off by default: with two shops on one
     * account, a payment for "11" elsewhere would settle order 11 here.
     */
    public static function parseOrderReference(
        ?string $reference,
        string $platform,
        string $storeToken,
        bool $acceptLegacy = false
    ): ?string {
        $reference = (string) $reference;
        if ($reference === '') {
            return null;
        }
        if (preg_match('/^([a-z0-9]+)-([a-f0-9]{6,64})-(.+)$/', $reference, $m)) {
            if ($m[1] !== $platform || $storeToken === '' || !hash_equals($storeToken, $m[2])) {
                return null;   // another shop's (or another platform's) invoice
            }
            // A retry attempt carries "-a<n>" (see orderReference); strip it.
            return preg_replace('/-a\d+$/', '', $m[3]);
        }
        return $acceptLegacy ? $reference : null;
    }

    /**
     * Map an event name onto what a shop should DO. Every cart plugin in this
     * repo maps through here so the platforms agree.
     *
     * paid              money is in — release the order
     * confirming        seen on-chain, not final yet — note it, do not release
     * underpaid         less than expected arrived; the window is still open
     * underpaid_expired the window closed on an under-payment — refund/contact
     * expired           nothing arrived before the window closed
     * cancelled         the invoice was cancelled
     * failed            settlement failed — needs a human
     * partial_forwarded a part payment was forwarded; the invoice is NOT paid —
     *                   note it, never release the order
     * test              POST /api/v1/webhooks/test — acknowledge, change nothing
     * ignore            forward.* or an event name this SDK predates
     *
     * Pass the event's `data`: a "paid" event name only counts as paid when
     * `data.status` is `paid` or `swept` (defence in depth). Without a status,
     * invoice.paid / invoice.swept still count (their name implies it) but
     * sweep.sent does not. A `partial_expired` status or a
     * `partial_settlement` field is never paid.
     */
    public static function classifyEvent(string $eventName, ?array $data = null): string
    {
        switch ($eventName) {
            case self::EVENT_INVOICE_PAID:
            case self::EVENT_INVOICE_SWEPT:
            case self::EVENT_SWEEP_SENT:
                return self::isPaidEvent($eventName, $data)
                    ? 'paid'
                    : (self::isPartialPayload($data) ? 'partial_forwarded' : 'ignore');
            case self::EVENT_INVOICE_PARTIAL_FORWARDED:
                return 'partial_forwarded';
            case self::EVENT_INVOICE_CONFIRMING:
                return 'confirming';
            case self::EVENT_INVOICE_PARTIAL:
                return 'underpaid';
            case self::EVENT_INVOICE_PARTIAL_EXPIRED:
                return 'underpaid_expired';
            case self::EVENT_INVOICE_EXPIRED:
                return 'expired';
            case self::EVENT_INVOICE_CANCELLED:
                return 'cancelled';
            case self::EVENT_INVOICE_FAILED:
                return 'failed';
            case self::EVENT_TEST:
                return 'test';
            default:
                return 'ignore';
        }
    }

    /**
     * True only when the event says the invoice is paid AND its payload agrees:
     * the name is invoice.paid / invoice.swept / sweep.sent and `data.status`
     * is `paid` or `swept`. A missing status is accepted for invoice.paid and
     * invoice.swept only. A part payment (`partial_expired` status or a
     * `partial_settlement` field) is never paid.
     */
    public static function isPaidEvent(string $eventName, ?array $data = null): bool
    {
        if ($eventName !== self::EVENT_INVOICE_PAID
            && $eventName !== self::EVENT_INVOICE_SWEPT
            && $eventName !== self::EVENT_SWEEP_SENT) {
            return false;
        }
        if (self::isPartialPayload($data)) {
            return false;
        }
        $status = (is_array($data) && isset($data['status']) && is_string($data['status'])) ? $data['status'] : '';
        if ($status === '') {
            return $eventName !== self::EVENT_SWEEP_SENT;
        }
        return $status === 'paid' || $status === 'swept';
    }

    /**
     * Does this paid invoice cover the order? '' when it does, else the reason.
     *
     * An order's total can change after an invoice was made, and the earlier
     * invoice's link stays payable: paying it must not complete the order. Pass
     * the event's `data` (or getInvoice()) with the order's CURRENT total and
     * currency, and release the order only on ''. Never less than the total,
     * never another currency; one cent of rounding is allowed.
     *
     * @param string|int|float $orderTotal
     */
    public static function paidProblem(array $invoice, $orderTotal, string $orderCurrency): string
    {
        $currency = isset($invoice['fiat_currency']) ? strtoupper(trim((string) $invoice['fiat_currency'])) : '';
        $price = isset($invoice['amount_fiat']) ? trim((string) $invoice['amount_fiat']) : '';
        if ($currency === '' || !is_numeric($price) || !is_numeric($orderTotal)) {
            return 'the invoice price is unknown';
        }
        if ($currency !== strtoupper(trim($orderCurrency))) {
            return 'the invoice was for ' . $price . ' ' . $currency . ', the order is in ' . strtoupper(trim($orderCurrency));
        }
        if (round((float) $price * 100) + 1 < round((float) $orderTotal * 100)) {
            return 'the invoice was for ' . $price . ' ' . $currency . ', the order total is now '
                . number_format((float) $orderTotal, 2, '.', '') . ' ' . $currency;
        }
        return '';
    }

    private static function isPartialPayload(?array $data): bool
    {
        return is_array($data)
            && ((isset($data['status']) && $data['status'] === 'partial_expired')
                || (array_key_exists('partial_settlement', $data) && $data['partial_settlement'] !== null));
    }

    /* --------------------------------------------------------------- helpers */

    /**
     * A forward's canonical id. `forward_id` is a deprecated but permanent alias
     * carrying the identical value — read `id`.
     */
    public static function forwardId(array $forward): string
    {
        if (isset($forward['id']) && is_string($forward['id'])) {
            return $forward['id'];
        }
        if (isset($forward['forward_id']) && is_string($forward['forward_id'])) {
            return $forward['forward_id'];
        }
        return '';
    }

    /**
     * Exact base units -> a display decimal string, without ever touching a
     * float. `fromBaseUnits('12345678', 8) === '0.12345678'`.
     */
    public static function fromBaseUnits(string $baseUnits, int $decimals): string
    {
        $negative = strncmp($baseUnits, '-', 1) === 0;
        $digits = ltrim($negative ? substr($baseUnits, 1) : $baseUnits, '+');
        if ($digits === '' || preg_match('/^[0-9]+$/', $digits) !== 1) {
            throw new ReceivifyException('Receivify fromBaseUnits: "' . $baseUnits . '" is not an integer string.');
        }
        if ($decimals <= 0) {
            $whole = ltrim($digits, '0');
            if ($whole === '') {
                $whole = '0';
            }
            return ($negative && $whole !== '0' ? '-' : '') . $whole;
        }
        $digits = str_pad($digits, $decimals + 1, '0', STR_PAD_LEFT);
        $whole = substr($digits, 0, strlen($digits) - $decimals);
        $frac = substr($digits, strlen($digits) - $decimals);
        $whole = ltrim($whole, '0');
        if ($whole === '') {
            $whole = '0';
        }
        return ($negative ? '-' : '') . $whole . '.' . $frac;
    }

    /**
     * A display decimal string -> exact base units, without touching a float.
     * `toBaseUnits('0.001', 8) === '100000'`. Extra fraction digits are an error
     * rather than a silent truncation.
     */
    public static function toBaseUnits(string $decimal, int $decimals): string
    {
        $value = trim($decimal);
        $negative = strncmp($value, '-', 1) === 0;
        if ($negative || strncmp($value, '+', 1) === 0) {
            $value = substr($value, 1);
        }
        if (preg_match('/^([0-9]*)(?:\.([0-9]*))?$/', $value, $m) !== 1 || ($m[1] === '' && !isset($m[2]))) {
            throw new ReceivifyException('Receivify toBaseUnits: "' . $decimal . '" is not a decimal number.');
        }
        $whole = $m[1] === '' ? '0' : $m[1];
        $frac = isset($m[2]) ? $m[2] : '';
        if (strlen($frac) > $decimals) {
            if (rtrim(substr($frac, $decimals), '0') !== '') {
                throw new ReceivifyException(
                    'Receivify toBaseUnits: "' . $decimal . '" has more precision than ' . $decimals . ' decimals allow.'
                );
            }
            $frac = substr($frac, 0, $decimals);
        }
        $frac = str_pad($frac, $decimals, '0', STR_PAD_RIGHT);
        $out = ltrim($whole . $frac, '0');
        if ($out === '') {
            $out = '0';
        }
        return ($negative && $out !== '0' ? '-' : '') . $out;
    }

    /* ------------------------------------------------ order payment details */

    /** Version of the array orderPayment() returns (stored on orders). */
    const PAYMENT_DETAILS_VERSION = 1;

    /** Statuses after which a payment is final: never walked back by a late event. */
    const PAID_STATUSES = ['paid', 'swept'];

    /** Display names for chain ids and single-network coins. */
    const NETWORK_NAMES = [
        'ethereum' => 'Ethereum', 'base' => 'Base', 'bsc' => 'BNB Chain', 'polygon' => 'Polygon',
        'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism', 'avalanche' => 'Avalanche', 'linea' => 'Linea',
        'berachain' => 'Berachain', 'solana' => 'Solana', 'tron' => 'Tron',
        'sepolia' => 'Sepolia testnet', 'base-sepolia' => 'Base Sepolia testnet', 'polygon-amoy' => 'Polygon Amoy testnet',
        'bsc-testnet' => 'BNB Chain testnet', 'arbitrum-sepolia' => 'Arbitrum Sepolia testnet',
        'optimism-sepolia' => 'Optimism Sepolia testnet', 'avalanche-fuji' => 'Avalanche Fuji testnet',
        'linea-sepolia' => 'Linea Sepolia testnet', 'berachain-bepolia' => 'Berachain Bepolia testnet',
        'btc' => 'Bitcoin', 'ltc' => 'Litecoin', 'doge' => 'Dogecoin', 'bch' => 'Bitcoin Cash',
        'zec' => 'Zcash', 'xmr' => 'Monero',
    ];

    /**
     * What a store keeps on its order about the Receivify payment, from any
     * invoice payload — a webhook's `data`, `getPublicInvoice()` or
     * `getInvoice()` — merged with what it kept before ($previous), so a later
     * event only ever adds to it:
     *
     *   invoice_id, status, asset, symbol, chain, network, decimals
     *   fiat_amount + fiat_currency   the order total LOCKED at invoice creation (never today's rate)
     *   fiat_received                 what arrived, at that same locked rate
     *   crypto_expected / crypto_received / amount_expected / amount_received
     *   payments[]                    txid, explorer_url (http/https only), confirmations, amount, amount_decimal, seen_at
     *   confirmations_required, paid_at
     *   balance                       none | under | exact | over, with difference (+ fiat_difference)
     *
     * Rules: a payment's txids accumulate (top-ups and partial payments), its
     * confirmations only grow, a paid invoice never reads unpaid again after an
     * out-of-order event, and a different invoice (a new payment attempt)
     * replaces the old one only when it has money or the old one had none.
     * Every string is plain data — escape it when you print it.
     */
    public static function orderPayment(array $invoice, ?array $previous = null): array
    {
        $prev = (is_array($previous) && isset($previous['v'])) ? $previous : null;
        $str = function ($key) use ($invoice) {
            return isset($invoice[$key]) && is_scalar($invoice[$key]) ? trim((string) $invoice[$key]) : '';
        };
        $id = $str('id');
        if ($prev !== null && $id !== '' && isset($prev['invoice_id']) && $prev['invoice_id'] !== '' && $prev['invoice_id'] !== $id) {
            // Another attempt. Keep the old one unless the new one carries money
            // or the old one never did.
            $newHasMoney = self::digitsCompare(self::digitsOnly($str('amount_received')), '0') > 0
                || (isset($invoice['payments']) && is_array($invoice['payments']) && count($invoice['payments']) > 0);
            $oldHasMoney = self::digitsCompare(isset($prev['amount_received']) ? (string) $prev['amount_received'] : '0', '0') > 0;
            if (!$newHasMoney && $oldHasMoney) {
                return $prev;
            }
            $prev = null;
        }
        $old = function ($key, $default = '') use ($prev) {
            return ($prev !== null && isset($prev[$key])) ? $prev[$key] : $default;
        };
        $pick = function ($value, $key) use ($old) {
            return $value !== '' ? $value : (string) $old($key, '');
        };

        $asset = strtolower($pick($str('asset'), 'asset'));
        $chain = array_key_exists('chain', $invoice) ? strtolower($str('chain')) : (string) $old('chain', '');
        $decimals = isset($invoice['decimals']) && is_numeric($invoice['decimals']) ? (int) $invoice['decimals']
            : ($prev !== null && isset($prev['decimals']) && is_int($prev['decimals']) ? $prev['decimals'] : null);

        // Status: an out-of-order "confirming" never un-pays a paid invoice.
        $status = strtolower($str('status'));
        $prevStatus = (string) $old('status', '');
        if ($status === '' || (in_array($prevStatus, self::PAID_STATUSES, true) && !in_array($status, self::PAID_STATUSES, true))) {
            $status = $prevStatus;
        }

        $expected = self::digitsOnly($str('amount_expected'));
        $expected = $expected !== '' ? $expected : (string) $old('amount_expected', '');
        $received = self::digitsOnly($str('amount_received'));
        $prevReceived = (string) $old('amount_received', '');
        // A late event never shrinks what arrived (nor its fiat value below).
        $staleReceived = $prevReceived !== '' && ($received === '' || self::digitsCompare($prevReceived, $received) > 0);
        if ($staleReceived) {
            $received = $prevReceived;
        }

        // The LOCKED fiat: the order's own price first, else fiat_value at the locked rate.
        $fv = isset($invoice['fiat_value']) && is_array($invoice['fiat_value']) ? $invoice['fiat_value'] : [];
        $fvStr = function ($key) use ($fv) {
            return isset($fv[$key]) && is_scalar($fv[$key]) ? trim((string) $fv[$key]) : '';
        };
        $fiatAmount = self::decimalOnly($str('amount_fiat'));
        $fiatAmount = $fiatAmount !== '' ? $fiatAmount : self::decimalOnly($fvStr('expected'));
        $fiatCurrency = strtoupper($str('fiat_currency') !== '' ? $str('fiat_currency') : $fvStr('currency'));
        if ($fiatAmount === '' || preg_match('/^[A-Z]{3}$/', $fiatCurrency) !== 1) {
            $fiatAmount = (string) $old('fiat_amount', '');
            $fiatCurrency = (string) $old('fiat_currency', '');
        }
        $fiatReceived = $staleReceived ? '' : self::decimalOnly($fvStr('received'));
        $fiatReceived = $fiatReceived !== '' ? $fiatReceived : (string) $old('fiat_received', '');
        $basis = $fvStr('basis') !== '' ? $fvStr('basis') : (string) $old('fiat_basis', '');

        $required = array_key_exists('confirmations_required', $invoice)
            ? (is_numeric($invoice['confirmations_required']) ? (int) $invoice['confirmations_required'] : null)
            : $old('confirmations_required', null);

        // Payments: union by txid, oldest first; confirmations only grow.
        $byTxid = [];
        foreach (array_merge((array) $old('payments', []), isset($invoice['payments']) && is_array($invoice['payments']) ? $invoice['payments'] : []) as $p) {
            if (!is_array($p) || !isset($p['txid']) || !is_string($p['txid'])) {
                continue;
            }
            $txid = trim($p['txid']);
            if (preg_match('/^(0x)?[0-9A-Za-z]{16,128}$/', $txid) !== 1) {
                continue;
            }
            $url = self::safeExplorerUrl(isset($p['explorer_url']) ? $p['explorer_url'] : '');
            $conf = isset($p['confirmations']) && is_numeric($p['confirmations']) ? max(0, (int) $p['confirmations']) : null;
            $amount = isset($p['amount']) && is_scalar($p['amount']) ? self::digitsOnly((string) $p['amount']) : '';
            $seen = isset($p['seen_at']) && is_string($p['seen_at']) && strtotime($p['seen_at']) !== false ? $p['seen_at'] : '';
            if (!isset($byTxid[$txid])) {
                $byTxid[$txid] = ['txid' => $txid, 'explorer_url' => $url, 'confirmations' => $conf, 'amount' => $amount, 'seen_at' => $seen];
                continue;
            }
            $cur = &$byTxid[$txid];
            if ($url !== '') {
                $cur['explorer_url'] = $url;
            }
            if ($conf !== null && ($cur['confirmations'] === null || $conf > $cur['confirmations'])) {
                $cur['confirmations'] = $conf;
            }
            if ($amount !== '') {
                $cur['amount'] = $amount;
            }
            if ($cur['seen_at'] === '' && $seen !== '') {
                $cur['seen_at'] = $seen;
            }
            unset($cur);
        }
        $payments = [];
        foreach (array_slice(array_values($byTxid), 0, 20) as $p) {
            $p['amount_decimal'] = ($p['amount'] !== '' && $decimals !== null) ? self::trimDecimal(self::fromBaseUnits($p['amount'], $decimals)) : '';
            $payments[] = $p;
        }

        $paidAt = $str('paid_at');
        $paidAt = (string) $old('paid_at', '') !== '' ? (string) $old('paid_at', '') : ($paidAt !== '' && strtotime($paidAt) !== false ? $paidAt : '');

        $out = [
            'v' => self::PAYMENT_DETAILS_VERSION,
            'invoice_id' => $id !== '' ? $id : (string) $old('invoice_id', ''),
            'status' => $status,
            'asset' => $asset,
            'symbol' => strtoupper($asset),
            'chain' => $chain,
            'network' => self::networkName($chain, $asset),
            'decimals' => $decimals,
            'amount_expected' => $expected,
            'amount_received' => $received,
            'crypto_expected' => ($expected !== '' && $decimals !== null) ? self::trimDecimal(self::fromBaseUnits($expected, $decimals)) : self::decimalOnly($str('amount_decimal')),
            'crypto_received' => ($received !== '' && $decimals !== null) ? self::trimDecimal(self::fromBaseUnits($received, $decimals)) : '',
            'fiat_amount' => $fiatAmount,
            'fiat_currency' => $fiatAmount !== '' ? $fiatCurrency : '',
            'fiat_received' => $fiatReceived,
            'fiat_basis' => $basis,
            'payments' => $payments,
            'confirmations_required' => $required,
            'paid_at' => $paidAt,
            'balance' => 'none',
            'difference' => '',
            'fiat_difference' => '',
            'updated_at' => time(),
        ];
        if ($out['crypto_expected'] === '' && $prev !== null) {
            $out['crypto_expected'] = (string) $old('crypto_expected', '');
        }

        // Under / over: compared in exact base units, never floats.
        if ($received !== '' && $expected !== '' && self::digitsCompare($received, '0') > 0) {
            $cmp = self::digitsCompare($received, $expected);
            $out['balance'] = $cmp < 0 ? 'under' : ($cmp > 0 ? 'over' : 'exact');
            if ($cmp !== 0 && $decimals !== null) {
                $diff = $cmp < 0 ? self::digitsSubtract($expected, $received) : self::digitsSubtract($received, $expected);
                $out['difference'] = self::trimDecimal(self::fromBaseUnits($diff, $decimals));
                if ($fiatAmount !== '' && $fiatReceived !== '') {
                    $out['fiat_difference'] = $cmp < 0 ? self::decimalSubtract($fiatAmount, $fiatReceived) : self::decimalSubtract($fiatReceived, $fiatAmount);
                }
            }
        }
        return $out;
    }

    /** True when $after differs from $before in anything but its timestamp. */
    public static function orderPaymentChanged(?array $before, array $after): bool
    {
        if (!is_array($before)) {
            return true;
        }
        unset($before['updated_at'], $after['updated_at']);
        return $before != $after;
    }

    /** The payments in $after whose txid is not in $before (new transactions to note once). */
    public static function newPayments(?array $before, array $after): array
    {
        $known = [];
        if (is_array($before) && isset($before['payments']) && is_array($before['payments'])) {
            foreach ($before['payments'] as $p) {
                if (isset($p['txid'])) {
                    $known[(string) $p['txid']] = true;
                }
            }
        }
        $out = [];
        foreach (isset($after['payments']) && is_array($after['payments']) ? $after['payments'] : [] as $p) {
            if (isset($p['txid']) && !isset($known[(string) $p['txid']])) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** An explorer link only if it is plain http(s) with no spaces or quotes; else ''. */
    public static function safeExplorerUrl($url): string
    {
        if (!is_string($url)) {
            return '';
        }
        $url = trim($url);
        if (strlen($url) > 500 || preg_match('#^https?://[^\s"\'<>\\\\]+$#i', $url) !== 1) {
            return '';
        }
        return $url;
    }

    /** `0x1234abcd…89ef01`: long enough to recognise, short enough for a table cell. */
    public static function shortTxid(string $txid): string
    {
        return strlen($txid) > 20 ? substr($txid, 0, 10) . "\u{2026}" . substr($txid, -8) : $txid;
    }

    /** "Base", "BNB Chain", "Bitcoin"; the chain wins, the coin names a single-network coin. */
    public static function networkName(string $chain, string $asset = ''): string
    {
        $key = strtolower(trim($chain));
        if ($key === '') {
            $key = strtolower(trim($asset));
        }
        if ($key === '') {
            return '';
        }
        return isset(self::NETWORK_NAMES[$key]) ? self::NETWORK_NAMES[$key] : ucfirst($key);
    }

    /** "12.50000000" -> "12.5", "3.000" -> "3". Never touches a float. */
    public static function trimDecimal(string $value): string
    {
        if (strpos($value, '.') === false) {
            return $value;
        }
        $value = rtrim(rtrim($value, '0'), '.');
        return $value === '' || $value === '-' ? '0' : $value;
    }

    /** "25.123 USDC" for a payment, or the invoice amount when none is given; '' when unknown. */
    public static function paymentAmountText(array $details, ?array $payment = null): string
    {
        $amount = $payment !== null ? (isset($payment['amount_decimal']) ? (string) $payment['amount_decimal'] : '')
            : (isset($details['crypto_expected']) ? (string) $details['crypto_expected'] : '');
        $symbol = isset($details['symbol']) ? (string) $details['symbol'] : '';
        return $amount === '' ? '' : trim($amount . ' ' . $symbol);
    }

    /**
     * The order's "Receivify payment" panel as escaped HTML (htmlspecialchars,
     * http(s)-only links). For platforms without their own escaping layer, or
     * to wrap in one. $labels overrides the English defaults (pass translated
     * strings); $opts: heading_tag (h2|h3|h4|strong), format_fiat(callable
     * amount, currency), format_date(callable iso), class (extra CSS class).
     */
    public static function paymentPanelHtml(array $details, array $labels = [], array $opts = []): string
    {
        if (empty($details['invoice_id']) && empty($details['payments'])) {
            return '';
        }
        $l = array_merge(self::paymentLabels(), $labels);
        $e = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        $fiat = isset($opts['format_fiat']) && is_callable($opts['format_fiat']) ? $opts['format_fiat'] : function ($amount, $currency) {
            return $amount . ' ' . $currency;
        };
        $date = isset($opts['format_date']) && is_callable($opts['format_date']) ? $opts['format_date'] : function ($iso) {
            $ts = strtotime((string) $iso);
            return $ts === false ? (string) $iso : gmdate('Y-m-d H:i', $ts) . ' UTC';
        };
        $tag = isset($opts['heading_tag']) && in_array($opts['heading_tag'], ['h2', 'h3', 'h4', 'strong'], true) ? $opts['heading_tag'] : 'h3';
        $class = isset($opts['class']) && preg_match('/^[A-Za-z0-9 _-]{1,80}$/', (string) $opts['class']) === 1 ? ' ' . $opts['class'] : '';
        $rows = self::paymentRows($details, $l, $fiat, $date);

        $html = '<div class="receivify-payment-panel' . $e($class) . '">';
        $html .= '<' . $tag . ' class="receivify-payment-title">' . $e($l['title']) . '</' . $tag . '>';
        $html .= '<table class="receivify-payment-table"><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><th scope="row">' . $e($row[0]) . '</th><td>' . $e($row[1]) . '</td></tr>';
        }
        $html .= '<tr><th scope="row">' . $e($l['transactions']) . '</th><td>';
        $html .= self::paymentTxListHtml($details, $l, $e);
        $html .= '</td></tr></tbody></table>';
        $note = self::paymentBalanceText($details, $l, $fiat);
        if ($note !== '') {
            $html .= '<p class="receivify-payment-balance receivify-payment-' . $e($details['balance']) . '">' . $e($note) . '</p>';
        }
        return $html . '</div>';
    }

    /**
     * The panel's label => value rows as PLAIN text (escape when printing), for
     * a platform that renders its own table (Magento, PDFs, emails).
     *
     * @return array<int,array{0:string,1:string}>
     */
    public static function paymentRows(array $details, array $labels = [], ?callable $formatFiat = null, ?callable $formatDate = null): array
    {
        $l = array_merge(self::paymentLabels(), $labels);
        $fiat = $formatFiat ?: function ($amount, $currency) {
            return $amount . ' ' . $currency;
        };
        $date = $formatDate ?: function ($iso) {
            $ts = strtotime((string) $iso);
            return $ts === false ? (string) $iso : gmdate('Y-m-d H:i', $ts) . ' UTC';
        };
        $rows = [];
        if (!empty($details['fiat_amount']) && !empty($details['fiat_currency'])) {
            $rows[] = [$l['fiat'], (string) $fiat($details['fiat_amount'], $details['fiat_currency'])];
        }
        $amount = self::paymentAmountText($details);
        if ($amount !== '') {
            $network = isset($details['network']) ? (string) $details['network'] : '';
            $rows[] = [$l['crypto'], $network !== '' ? sprintf($l['on_network'], $amount, $network) : $amount];
        }
        if (!empty($details['crypto_received']) && self::digitsCompare(isset($details['amount_received']) ? (string) $details['amount_received'] : '0', '0') > 0) {
            $text = trim($details['crypto_received'] . ' ' . (isset($details['symbol']) ? $details['symbol'] : ''));
            if (!empty($details['fiat_received']) && !empty($details['fiat_currency'])) {
                $text .= ' (' . $fiat($details['fiat_received'], $details['fiat_currency']) . ')';
            }
            $rows[] = [$l['received'], $text];
        }
        $status = isset($details['status']) ? (string) $details['status'] : '';
        if ($status !== '') {
            $rows[] = [$l['status'], isset($l['status_' . $status]) ? $l['status_' . $status] : ucfirst($status)];
        }
        if (!empty($details['paid_at'])) {
            $rows[] = [$l['paid_at'], (string) $date($details['paid_at'])];
        }
        return $rows;
    }

    /** "3 of 6 confirmations", "Confirmed", or '' for one payment. */
    public static function paymentConfirmationsText(array $details, array $payment, array $labels = []): string
    {
        $l = array_merge(self::paymentLabels(), $labels);
        $required = isset($details['confirmations_required']) && is_int($details['confirmations_required']) ? $details['confirmations_required'] : null;
        $conf = isset($payment['confirmations']) && is_int($payment['confirmations']) ? $payment['confirmations'] : null;
        $paid = in_array(isset($details['status']) ? $details['status'] : '', self::PAID_STATUSES, true);
        if ($conf !== null && $required !== null && $required > 0) {
            return $conf >= $required ? $l['confirmed'] : sprintf($l['confirmations'], $conf, $required);
        }
        return $paid ? $l['confirmed'] : '';
    }

    /** "Underpaid: 0.5 USDC short (0.50 USD)" / "Overpaid: …" / ''. */
    public static function paymentBalanceText(array $details, array $labels = [], ?callable $formatFiat = null): string
    {
        $l = array_merge(self::paymentLabels(), $labels);
        $balance = isset($details['balance']) ? $details['balance'] : 'none';
        if (($balance !== 'under' && $balance !== 'over') || empty($details['difference'])) {
            return '';
        }
        $text = trim($details['difference'] . ' ' . (isset($details['symbol']) ? $details['symbol'] : ''));
        if (!empty($details['fiat_difference']) && !empty($details['fiat_currency'])) {
            $fiat = $formatFiat ?: function ($amount, $currency) {
                return $amount . ' ' . $currency;
            };
            $text .= ' (' . $fiat($details['fiat_difference'], $details['fiat_currency']) . ')';
        }
        return sprintf($balance === 'under' ? $l['underpaid'] : $l['overpaid'], $text);
    }

    /** English defaults for the panel; every key can be overridden with a translation. */
    public static function paymentLabels(): array
    {
        return [
            'title' => 'Receivify payment',
            'fiat' => 'Order total (locked)',
            'crypto' => 'Crypto amount',
            'on_network' => '%1$s on %2$s',
            'received' => 'Received',
            'status' => 'Status',
            'paid_at' => 'Paid at',
            'transactions' => 'Transactions',
            'no_transactions' => 'No transaction seen yet.',
            'copy' => 'Copy',
            'copied' => 'Copied',
            'view' => 'View on the block explorer',
            'confirmations' => '%1$d of %2$d confirmations',
            'confirmed' => 'Confirmed',
            'underpaid' => 'Underpaid: %s short.',
            'overpaid' => 'Overpaid: %s extra.',
            'status_pending' => 'Awaiting payment',
            'status_confirming' => 'Payment detected, confirming',
            'status_partial' => 'Underpaid',
            'status_paid' => 'Paid',
            'status_swept' => 'Paid',
            'status_expired' => 'Expired',
            'status_cancelled' => 'Cancelled',
            'status_failed' => 'Failed',
        ];
    }

    /** The transaction list (escaped HTML) for paymentPanelHtml(). */
    private static function paymentTxListHtml(array $details, array $l, callable $e): string
    {
        $payments = isset($details['payments']) && is_array($details['payments']) ? $details['payments'] : [];
        if (!$payments) {
            return '<span class="receivify-payment-none">' . $e($l['no_transactions']) . '</span>';
        }
        $html = '<ul class="receivify-payment-txs" style="list-style:none;margin:0;padding:0">';
        foreach ($payments as $p) {
            $txid = (string) $p['txid'];
            $short = self::shortTxid($txid);
            $url = self::safeExplorerUrl(isset($p['explorer_url']) ? $p['explorer_url'] : '');
            $html .= '<li class="receivify-payment-tx">';
            $html .= $url !== ''
                ? '<a href="' . $e($url) . '" target="_blank" rel="noopener noreferrer" title="' . $e($l['view'] . ': ' . $txid) . '"><code>' . $e($short) . '</code></a>'
                : '<code title="' . $e($txid) . '">' . $e($short) . '</code>';
            // No quotes in the handler: the txid travels in a data attribute.
            $html .= ' <button type="button" class="receivify-copy" data-copy="' . $e($txid) . '" data-done="' . $e($l['copied']) . '"'
                . ' onclick="if(navigator.clipboard){navigator.clipboard.writeText(this.dataset.copy);this.textContent=this.dataset.done}">'
                . $e($l['copy']) . '</button>';
            $bits = [];
            $amount = self::paymentAmountText($details, $p);
            if ($amount !== '') {
                $bits[] = $amount;
            }
            $conf = self::paymentConfirmationsText($details, $p, $l);
            if ($conf !== '') {
                $bits[] = $conf;
            }
            if ($bits) {
                $html .= ' <span class="receivify-payment-meta">' . $e(implode(' · ', $bits)) . '</span>';
            }
            $html .= '</li>';
        }
        return $html . '</ul>';
    }

    /** Only ASCII digits (a base-unit amount), or ''. Leading zeros removed. */
    private static function digitsOnly(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^[0-9]+$/', $value) !== 1) {
            return '';
        }
        $value = ltrim($value, '0');
        return $value === '' ? '0' : $value;
    }

    /** A non-negative decimal string ("25.00"), or ''. */
    private static function decimalOnly(string $value): string
    {
        $value = trim($value);
        return preg_match('/^[0-9]+(\.[0-9]+)?$/', $value) === 1 ? $value : '';
    }

    /** Compare two non-negative integer strings: -1, 0 or 1. */
    private static function digitsCompare(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if (strlen($a) !== strlen($b)) {
            return strlen($a) < strlen($b) ? -1 : 1;
        }
        $c = strcmp($a, $b);
        return $c < 0 ? -1 : ($c > 0 ? 1 : 0);
    }

    /** $a - $b for non-negative integer strings with $a >= $b. */
    private static function digitsSubtract(string $a, string $b): string
    {
        $a = ltrim($a, '0');
        $b = str_pad(ltrim($b, '0'), strlen($a), '0', STR_PAD_LEFT);
        $out = '';
        $borrow = 0;
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            $d = (int) $a[$i] - (int) $b[$i] - $borrow;
            $borrow = $d < 0 ? 1 : 0;
            $out = (string) ($d + ($borrow ? 10 : 0)) . $out;
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    /** $a - $b for non-negative decimal strings with $a >= $b, at the wider precision. */
    private static function decimalSubtract(string $a, string $b): string
    {
        $fa = strpos($a, '.') !== false ? strlen($a) - strpos($a, '.') - 1 : 0;
        $fb = strpos($b, '.') !== false ? strlen($b) - strpos($b, '.') - 1 : 0;
        $dp = max($fa, $fb);
        $ia = str_replace('.', '', $a) . str_repeat('0', $dp - $fa);
        $ib = str_replace('.', '', $b) . str_repeat('0', $dp - $fb);
        if (self::digitsCompare($ia, $ib) < 0) {
            return '';
        }
        return $dp > 0 ? self::fromBaseUnits(self::digitsSubtract($ia, $ib), $dp) : self::digitsSubtract($ia, $ib);
    }

    /* ------------------------------------------------------------- internals */

    /** Sentinel for "key not present", distinct from a null value. */
    const MISSING = "\0receivify-missing\0";

    /**
     * @param callable $lister
     * @return Generator<int,array>
     */
    private function autoPage(callable $lister, array $params): Generator
    {
        $seen = [];
        while (true) {
            /** @var ReceivifyList $page */
            $page = call_user_func($lister, $params);
            foreach ($page->data as $item) {
                yield $item;
            }
            if (!$page->has_more || $page->next_cursor === null) {
                return;
            }
            if (isset($seen[$page->next_cursor])) {
                throw new ReceivifyException('Receivify pagination: the server repeated a cursor — refusing to loop forever.');
            }
            $seen[$page->next_cursor] = true;
            $params['cursor'] = $page->next_cursor;
        }
    }

    /**
     * @param array $options query, json, auth, idempotency_key, retryable
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function send(string $method, string $path, array $options = []): array
    {
        $auth = !array_key_exists('auth', $options) || $options['auth'];
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];

        $body = null;
        if (isset($options['json'])) {
            $body = json_encode($options['json'], JSON_UNESCAPED_SLASHES);
            if ($body === false) {
                throw new ReceivifyException('Receivify: request body could not be JSON-encoded.');
            }
            $headers['Content-Type'] = 'application/json';
        }

        if ($auth) {
            if ($this->apiKey === '') {
                throw new ReceivifyException('Receivify: an API key is required for ' . $method . ' ' . $path . '.');
            }
            // Header only — the key is never a query parameter and is never logged.
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }

        $idempotencyKey = isset($options['idempotency_key']) ? (string) $options['idempotency_key'] : '';
        if ($idempotencyKey !== '') {
            // Longer values are truncated to 255 server-side; do it here so the
            // key we send is the key that is stored.
            $headers['Idempotency-Key'] = substr($idempotencyKey, 0, 255);
        }

        // Retry only what is SAFE: GET, the idempotent DELETE, and anything
        // carrying an Idempotency-Key. Blind-retrying a bare mutating call is
        // how you charge someone twice.
        $retryable = array_key_exists('retryable', $options)
            ? (bool) $options['retryable']
            : ($method === 'GET' || $method === 'DELETE' || $idempotencyKey !== '');

        $url = $this->apiUrl . $path;
        $query = isset($options['query']) ? self::cleanQuery($options['query']) : [];
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $attempt = 0;
        while (true) {
            try {
                $res = $this->dispatch($method, $url, $headers, $body);
            } catch (ReceivifyConnectionError $e) {
                if ($retryable && $attempt < $this->maxRetries) {
                    $this->pause($this->backoff($attempt, []));
                    $attempt++;
                    continue;
                }
                throw $e;
            }

            if ($res['status'] >= 200 && $res['status'] < 300) {
                return $res;
            }
            if ($retryable && $attempt < $this->maxRetries && ($res['status'] === 429 || $res['status'] >= 500)) {
                $this->pause($this->backoff($attempt, $res['headers']));
                $attempt++;
                continue;
            }
            throw self::apiError($res);
        }
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private function dispatch(string $method, string $url, array $headers, ?string $body): array
    {
        if ($this->transport !== null) {
            $res = call_user_func($this->transport, [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => $body,
                'timeout' => $this->timeout,
            ]);
            if (!is_array($res) || !isset($res['status'])) {
                throw new ReceivifyException('Receivify: the injected transport returned an unusable response.');
            }
            return [
                'status' => (int) $res['status'],
                'headers' => isset($res['headers']) && is_array($res['headers']) ? $res['headers'] : [],
                'body' => isset($res['body']) ? (string) $res['body'] : '',
            ];
        }

        if (!function_exists('curl_init')) {
            throw new ReceivifyException('Receivify: ext-curl is not available. Inject a transport with setTransport().');
        }

        $flat = [];
        foreach ($headers as $name => $value) {
            $flat[] = $name . ': ' . $value;
        }

        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $flat,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            // Never follow a redirect: it would replay the Authorization header
            // at whatever host the redirect names.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$responseHeaders) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new ReceivifyConnectionError('Receivify request failed: ' . $err);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => (string) $raw];
    }

    /** Turn a non-2xx response into the right typed exception. */
    private static function apiError(array $res): ReceivifyApiError
    {
        $decoded = json_decode($res['body'], true);
        $code = '';
        $detail = '';
        if (is_array($decoded)) {
            if (isset($decoded['error']) && is_string($decoded['error'])) {
                $code = $decoded['error'];
            }
            if (isset($decoded['detail']) && is_string($decoded['detail'])) {
                $detail = $decoded['detail'];
            }
        }
        if ($detail === '') {
            $detail = $res['body'] === ''
                ? 'HTTP ' . $res['status'] . ' with an empty body.'
                : 'HTTP ' . $res['status'] . ': ' . substr($res['body'], 0, 500);
        }

        // Frozen code set -> typed exception. An UNKNOWN code deliberately falls
        // through to ReceivifyApiError, so a future code never crashes an older SDK.
        $map = [
            'bad_request' => 'ReceivifyBadRequestError',
            'bad_ticker' => 'ReceivifyBadTickerError',
            'bad_destination' => 'ReceivifyBadDestinationError',
            'asset_unavailable' => 'ReceivifyAssetUnavailableError',
            'amount_too_low' => 'ReceivifyAmountTooLowError',
            'suspended' => 'ReceivifySuspendedError',
            'limit_exceeded' => 'ReceivifyLimitExceededError',
            'invalid_code' => 'ReceivifyInvalidCodeError',
            'no_setup' => 'ReceivifyNoSetupError',
            'not_enabled' => 'ReceivifyNotEnabledError',
            'no_target' => 'ReceivifyNoTargetError',
            'invalid_token' => 'ReceivifyInvalidTokenError',
            // Newer codes share the closest existing class; getErrorCode() tells them apart.
            'payout_address_mismatch' => 'ReceivifyBadDestinationError',
            'unauthorized' => 'ReceivifyUnauthorizedError',
            'bad_signature' => 'ReceivifyBadSignatureError',
            'totp_required' => 'ReceivifyUnauthorizedError',
            'totp_invalid' => 'ReceivifyInvalidCodeError',
            'email_code_required' => 'ReceivifyUnauthorizedError',
            'email_code_invalid' => 'ReceivifyInvalidCodeError',
            'telegram_code_required' => 'ReceivifyUnauthorizedError',
            'telegram_code_invalid' => 'ReceivifyInvalidCodeError',
            'email_unverified' => 'ReceivifyApiError',
            'signup_disabled' => 'ReceivifySignupDisabledError',
            'customer_emails_locked' => 'ReceivifyApiError',
            'not_available' => 'ReceivifyApiError',
            'not_found' => 'ReceivifyNotFoundError',
            'already_exists' => 'ReceivifyAlreadyExistsError',
            'already_enabled' => 'ReceivifyAlreadyEnabledError',
            'not_allowed' => 'ReceivifyNotAllowedError',
            'payout_address_missing' => 'ReceivifyNotAllowedError',
            'rate_limited' => 'ReceivifyRateLimitedError',
            'totp_locked' => 'ReceivifyRateLimitedError',
            'internal' => 'ReceivifyInternalError',
            'upstream_error' => 'ReceivifyUpstreamError',
            'rate_unavailable' => 'ReceivifyRateUnavailableError',
        ];
        $class = isset($map[$code]) ? $map[$code] : 'ReceivifyApiError';

        return new $class($code, $detail, (int) $res['status'], $res['headers'], $res['body']);
    }

    /** @return array the decoded JSON object */
    private function decodeObject(array $res): array
    {
        if (trim($res['body']) === '') {
            return [];
        }
        $decoded = json_decode($res['body'], true);
        if (!is_array($decoded)) {
            throw new ReceivifyException('Receivify: the response was not JSON: ' . substr($res['body'], 0, 200));
        }
        return $decoded;
    }

    /** Seconds to wait before the next attempt. */
    private function backoff(int $attempt, array $headers): float
    {
        if (isset($headers['retry-after']) && is_numeric($headers['retry-after'])) {
            $delay = (float) $headers['retry-after'];
        } elseif (isset($headers['x-ratelimit-reset']) && is_numeric($headers['x-ratelimit-reset'])) {
            $delay = (float) $headers['x-ratelimit-reset'] - time();
        } else {
            $delay = 0.5 * pow(2, $attempt);
        }
        if ($delay < 0.1) {
            $delay = 0.5 * pow(2, $attempt);
        }
        // Jitter so a fleet of workers does not retry in lockstep.
        $delay += mt_rand(0, 250) / 1000;
        return min($delay, $this->maxRetryDelay);
    }

    private function pause(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) round($seconds * 1000000));
        }
    }

    /** @return array<int,string> unique, non-empty, in order */
    private static function normaliseSecrets($secrets): array
    {
        if ($secrets === null) {
            return [];
        }
        if (is_string($secrets)) {
            $secrets = [$secrets];
        }
        if (!is_array($secrets)) {
            return [];
        }
        $out = [];
        foreach ($secrets as $secret) {
            if (!is_string($secret)) {
                continue;
            }
            $secret = trim($secret);
            if ($secret !== '' && !in_array($secret, $out, true)) {
                $out[] = $secret;
            }
        }
        return $out;
    }

    /**
     * `t=<unix>,v1=<hex>` -> the timestamp (both raw and int) and every v1 value.
     *
     * @return array{t:string,timestamp:int,signatures:array<int,string>}|null
     */
    private static function parseSignatureHeader(string $header): ?array
    {
        $t = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            $key = strtolower(trim($kv[0]));
            $value = trim($kv[1]);
            if ($key === 't' && $t === null) {
                $t = $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = strtolower($value);
            }
        }
        if ($t === null || $signatures === [] || preg_match('/^[0-9]+$/', $t) !== 1) {
            return null;
        }
        // The signed payload uses the timestamp EXACTLY as it arrived on the wire.
        return ['t' => $t, 'timestamp' => (int) $t, 'signatures' => $signatures];
    }

    /** @return array only the listed keys that are actually present */
    private static function pick(array $source, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== null) {
                $out[$key] = $source[$key];
            }
        }
        return $out;
    }

    /**
     * First present alias.
     *
     * @param bool $allowNull when true, a present-but-null key wins and null is
     *                        returned; MISSING means no alias was present at all
     * @return mixed
     */
    private static function firstOf(array $source, array $keys, bool $allowNull = false)
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $source)) {
                if ($source[$key] === null && !$allowNull) {
                    continue;
                }
                return $source[$key];
            }
        }
        return $allowNull ? self::MISSING : null;
    }

    /** Pull `idempotency_key` out of either bag, leaving neither in the body. */
    private static function takeIdempotencyKey(array &$params, array $opts): string
    {
        $key = '';
        foreach (['idempotency_key', 'Idempotency-Key', 'idempotencyKey'] as $name) {
            if (isset($opts[$name]) && $opts[$name] !== '') {
                $key = (string) $opts[$name];
                break;
            }
            if (isset($params[$name]) && $params[$name] !== '') {
                $key = (string) $params[$name];
                unset($params[$name]);
                break;
            }
        }
        unset($params['idempotency_key'], $params['Idempotency-Key'], $params['idempotencyKey']);
        return $key;
    }

    /**
     * Money never becomes a float on the way out either. A float that arrives
     * from a legacy caller is rendered exactly rather than through the locale.
     *
     * @param mixed $value
     * @return string
     */
    private static function numberToString($value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            $out = rtrim(rtrim(sprintf('%.8F', $value), '0'), '.');
            return $out === '' || $out === '-' ? '0' : $out;
        }
        return (string) $value;
    }

    /** Drop nulls and empty strings so they never reach the query string. */
    private static function cleanQuery($query): array
    {
        if (!is_array($query)) {
            return [];
        }
        $out = [];
        foreach ($query as $key => $value) {
            if ($value === null || $value === '' || is_array($value)) {
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $out[$key] = (string) $value;
        }
        return $out;
    }
}
