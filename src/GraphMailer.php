<?php

namespace humaninitiative\graph\mailer;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Yii;
use yii\base\InvalidConfigException;
use yii\caching\CacheInterface;
use yii\di\Instance;
use yii\mail\BaseMailer;

/**
 * Mailer Yii2 yang mengirim lewat Microsoft Graph `POST /users/{email}/sendMail`
 * (izin aplikasi `Mail.Send`, alur client credentials).
 *
 * Karena turunan {@see BaseMailer}, perilakunya sama dengan mailer Yii lain:
 * `compose('view', $params)`, `compose(['html' => ..., 'text' => ...])`, `viewPath`,
 * `htmlLayout`/`textLayout`, `view` (kelas View khusus), `useFileTransport`,
 * `sendMultiple()`, event `beforeSend`/`afterSend`.
 *
 * Konfigurasi tidak divalidasi saat aplikasi boot (agar tes/konsol tanpa kredensial tetap jalan);
 * pengiriman tanpa kredensial melempar {@see InvalidConfigException}.
 * Kegagalan dari Graph dicatat ke log dan `send()` mengembalikan `false`
 * (atau melempar {@see GraphMailerException} bila `throwOnError` = true).
 */
class GraphMailer extends BaseMailer
{
    const TOKEN_URL = 'https://login.microsoftonline.com/%s/oauth2/v2.0/token';
    const SCOPE = 'https://graph.microsoft.com/.default';

    /** @var string|null Directory (tenant) ID */
    public $tenantId;
    /** @var string|null Application (client) ID */
    public $clientId;
    /** @var string|null Client secret */
    public $clientSecret;
    /** @var string|null Mailbox pengirim (UPN/alamat) yang dipakai di URL sendMail */
    public $email;

    /**
     * @var bool true: alamat From selalu diganti dengan mailbox {@see $email}
     * (nama tampilan dari setFrom tetap dipakai). Pakai ini bila aplikasi memanggil
     * setFrom() dengan alamat lain dan mailbox tidak punya izin "Send As" untuk alamat itu;
     * tanpa izin tersebut Graph menolak pesan (ErrorSendAsDenied).
     */
    public $forceSender = false;

    /** @var bool simpan salinan di folder Sent Items mailbox */
    public $saveToSentItems = true;

    /** @var bool lempar GraphMailerException alih-alih mengembalikan false saat Graph gagal */
    public $throwOnError = false;

    /** @var string URL dasar Graph */
    public $graphUrl = 'https://graph.microsoft.com/v1.0';

    /** @var float batas waktu HTTP (detik) */
    public $timeout = 30;

    /**
     * @var CacheInterface|array|string|false cache token. Default: komponen `cache` aplikasi bila ada.
     * false = tanpa cache (token diminta tiap pengiriman).
     */
    public $cache = 'cache';

    /** @var ClientInterface|array|null klien HTTP Guzzle (bisa diganti untuk tes) */
    public $httpClient;

    /** {@inheritdoc} */
    public $messageClass = GraphMessage::class;

    /** @var string|null token di memori untuk request ini */
    private $_token;
    private $_tokenExpiresAt = 0;

    /**
     * Kirim lewat Graph. Dipanggil BaseMailer::send() bila useFileTransport = false.
     *
     * @param GraphMessage $message
     * @return bool
     */
    protected function sendMessage($message)
    {
        if (!$message instanceof GraphMessage) {
            throw new InvalidConfigException('Message must be an instance of ' . GraphMessage::class . '.');
        }
        $this->ensureConfigured();

        try {
            $payload = $this->buildPayload($message);
        } catch (\Throwable $e) {
            return $this->fail('Failed to build Graph mail payload: ' . $e->getMessage(), $e);
        }

        $url = rtrim($this->graphUrl, '/') . '/users/' . rawurlencode($this->email) . '/sendMail';

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $response = $this->getHttpClient()->request('POST', $url, [
                    'headers' => ['Authorization' => 'Bearer ' . $this->getAccessToken($attempt > 1)],
                    'json' => $payload,
                    'timeout' => $this->timeout,
                    'http_errors' => false,
                ]);
            } catch (GuzzleException $e) {
                return $this->fail('Graph sendMail request failed: ' . $e->getMessage(), $e);
            } catch (GraphMailerException $e) {
                return $this->fail($e->getMessage(), $e);
            }

            $status = $response->getStatusCode();
            if ($status === 202) {
                return true;
            }
            if ($status === 401 && $attempt === 1) {
                // Token kedaluwarsa/dicabut: minta token baru sekali lagi.
                $this->invalidateToken();
                continue;
            }
            return $this->fail('Graph sendMail returned HTTP ' . $status . ': ' . self::shortBody($response));
        }

        return false;
    }

    /**
     * Susun body JSON untuk sendMail.
     *
     * @param GraphMessage $message
     * @return array
     */
    public function buildPayload(GraphMessage $message)
    {
        $html = $message->getHtmlBody();
        $text = $message->getTextBody();

        $to = self::recipients($message->getTo());
        $cc = self::recipients($message->getCc());
        $bcc = self::recipients($message->getBcc());
        if (!$to && !$cc && !$bcc) {
            throw new GraphMailerException('Message has no recipients.');
        }

        $graphMessage = [
            'subject' => (string) $message->getSubject(),
            'body' => $html !== null && $html !== ''
                ? ['contentType' => 'HTML', 'content' => (string) $html]
                : ['contentType' => 'Text', 'content' => (string) $text],
            'toRecipients' => $to,
        ];
        if ($cc) {
            $graphMessage['ccRecipients'] = $cc;
        }
        if ($bcc) {
            $graphMessage['bccRecipients'] = $bcc;
        }
        $replyTo = self::recipients($message->getReplyTo());
        if ($replyTo) {
            $graphMessage['replyTo'] = $replyTo;
        }

        $from = GraphMessage::normalizeAddresses($message->getFrom());
        $from = $from ? $from[0] : ['address' => $this->email, 'name' => null];
        if ($this->forceSender) {
            $from['address'] = $this->email;
        }
        $graphMessage['from'] = self::recipient($from);

        $headers = [];
        foreach ($message->getHeaders() as $header) {
            if (stripos($header['name'], 'x-') === 0) {
                $headers[] = $header;
            }
        }
        if ($headers) {
            $graphMessage['internetMessageHeaders'] = $headers;
        }

        $attachments = [];
        foreach ($message->getAttachments() as $attachment) {
            if (isset($attachment['path'])) {
                $content = @file_get_contents($attachment['path']);
                if ($content === false) {
                    throw new GraphMailerException('Cannot read attachment: ' . $attachment['path']);
                }
            } else {
                $content = (string) $attachment['content'];
            }
            $item = [
                '@odata.type' => '#microsoft.graph.fileAttachment',
                'name' => $attachment['name'],
                'contentType' => $attachment['type'],
                'contentBytes' => base64_encode($content),
            ];
            if (!empty($attachment['inline'])) {
                $item['isInline'] = true;
                $item['contentId'] = $attachment['contentId'];
            }
            $attachments[] = $item;
        }
        if ($attachments) {
            $graphMessage['attachments'] = $attachments;
        }

        return ['message' => $graphMessage, 'saveToSentItems' => (bool) $this->saveToSentItems];
    }

    /**
     * Ambil access token (dari memori, cache, atau endpoint token Microsoft).
     *
     * @param bool $refresh paksa minta token baru
     * @return string
     * @throws GraphMailerException
     */
    protected function getAccessToken($refresh = false)
    {
        if (!$refresh && $this->_token !== null && $this->_tokenExpiresAt > time()) {
            return $this->_token;
        }

        $cache = $this->getCache();
        $key = $this->getTokenCacheKey();
        if (!$refresh && $cache !== null) {
            $cached = $cache->get($key);
            if (is_array($cached) && isset($cached['token'], $cached['expiresAt']) && $cached['expiresAt'] > time()) {
                $this->_token = $cached['token'];
                $this->_tokenExpiresAt = $cached['expiresAt'];
                return $this->_token;
            }
        }

        try {
            $response = $this->getHttpClient()->request('POST', sprintf(self::TOKEN_URL, rawurlencode($this->tenantId)), [
                'form_params' => [
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'scope' => self::SCOPE,
                    'grant_type' => 'client_credentials',
                ],
                'timeout' => $this->timeout,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new GraphMailerException('Failed to request Microsoft Graph access token: ' . $e->getMessage(), 0, $e);
        }

        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($data) || empty($data['access_token'])) {
            // Jangan sertakan body mentah: bisa memuat detail tenant/aplikasi.
            $error = is_array($data) && isset($data['error']) ? (string) $data['error'] : 'invalid response';
            throw new GraphMailerException('Failed to authenticate with Microsoft Graph (HTTP ' . $response->getStatusCode() . ', ' . $error . ').');
        }

        $ttl = max(60, (int) ($data['expires_in'] ?? 3599) - 300);
        $this->_token = $data['access_token'];
        $this->_tokenExpiresAt = time() + $ttl;
        if ($cache !== null) {
            $cache->set($key, ['token' => $this->_token, 'expiresAt' => $this->_tokenExpiresAt], $ttl);
        }

        return $this->_token;
    }

    /**
     * Kunci cache token, unik per tenant + aplikasi (aman bila beberapa aplikasi berbagi cache).
     */
    protected function getTokenCacheKey()
    {
        return [__CLASS__, 'token', (string) $this->tenantId, (string) $this->clientId];
    }

    protected function invalidateToken()
    {
        $this->_token = null;
        $this->_tokenExpiresAt = 0;
        $cache = $this->getCache();
        if ($cache !== null) {
            $cache->delete($this->getTokenCacheKey());
        }
    }

    /**
     * @return CacheInterface|null
     */
    protected function getCache()
    {
        if ($this->cache === false || $this->cache === null) {
            return null;
        }
        if (is_string($this->cache)) {
            if (Yii::$app === null || !Yii::$app->has($this->cache)) {
                return null;
            }
        }
        if (!$this->cache instanceof CacheInterface) {
            $this->cache = Instance::ensure($this->cache, CacheInterface::class);
        }
        return $this->cache;
    }

    /**
     * @return ClientInterface
     */
    protected function getHttpClient()
    {
        if (!$this->httpClient instanceof ClientInterface) {
            $this->httpClient = is_array($this->httpClient)
                ? Yii::createObject($this->httpClient)
                : new Client();
        }
        return $this->httpClient;
    }

    /**
     * @throws InvalidConfigException
     */
    protected function ensureConfigured()
    {
        $missing = [];
        foreach (['tenantId', 'clientId', 'clientSecret', 'email'] as $property) {
            if ($this->$property === null || $this->$property === '' || $this->$property === false) {
                $missing[] = $property;
            }
        }
        if ($missing) {
            throw new InvalidConfigException('GraphMailer is not configured: ' . implode(', ', $missing) . ' is empty (see OUTLOOK_* env).');
        }
    }

    private function fail($reason, $previous = null)
    {
        Yii::error($reason, __METHOD__);
        if ($this->throwOnError) {
            throw new GraphMailerException($reason, 0, $previous);
        }
        return false;
    }

    private static function recipients($addresses)
    {
        return array_map([self::class, 'recipient'], GraphMessage::normalizeAddresses($addresses));
    }

    private static function recipient(array $item)
    {
        $address = ['address' => $item['address']];
        if ($item['name'] !== null) {
            $address['name'] = $item['name'];
        }
        return ['emailAddress' => $address];
    }

    private static function shortBody(ResponseInterface $response)
    {
        $data = json_decode((string) $response->getBody(), true);
        if (is_array($data) && isset($data['error']['code'])) {
            return $data['error']['code'] . (isset($data['error']['message']) ? ' - ' . $data['error']['message'] : '');
        }
        return substr((string) $response->getBody(), 0, 300);
    }
}
