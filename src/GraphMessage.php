<?php

namespace humaninitiative\graph\mailer;

use yii\mail\BaseMessage;

/**
 * Pesan email untuk {@see GraphMailer}.
 *
 * Mengikuti {@see \yii\mail\MessageInterface}, jadi format alamat Yii berlaku:
 * `'a@b.com'`, `['a@b.com', 'c@d.com']`, atau `['a@b.com' => 'Nama']`.
 *
 * Nilai yang sudah di-set bisa dibaca lewat getter atau properti magis
 * (`$message->to`, `$message->subject`, `$message->htmlBody`, `$message->attachments`, ...),
 * sama seperti versi 0.x.
 */
class GraphMessage extends BaseMessage
{
    private $_charset = 'utf-8';
    private $_from;
    private $_to = [];
    private $_cc = [];
    private $_bcc = [];
    private $_replyTo = [];
    private $_subject;
    private $_textBody;
    private $_htmlBody;
    private $_attachments = [];
    private $_headers = [];

    /**
     * Kompatibel dengan versi 0.x (`new GraphMessage($mailer)`) dan dengan
     * `Yii::createObject(['class' => GraphMessage::class, 'mailer' => $mailer])` dari BaseMailer.
     *
     * @param GraphMailer|array|null $mailer
     * @param array $config
     */
    public function __construct($mailer = null, $config = [])
    {
        if (is_array($mailer)) {
            $config = $mailer;
        } elseif ($mailer !== null) {
            $this->mailer = $mailer;
        }
        parent::__construct($config);
    }

    public function getCharset()
    {
        return $this->_charset;
    }

    public function setCharset($charset)
    {
        $this->_charset = $charset;
        return $this;
    }

    public function getFrom()
    {
        return $this->_from;
    }

    public function setFrom($from)
    {
        $this->_from = $from;
        return $this;
    }

    public function getTo()
    {
        return $this->_to;
    }

    public function setTo($to)
    {
        $this->_to = self::toArray($to);
        return $this;
    }

    public function getReplyTo()
    {
        return $this->_replyTo;
    }

    /**
     * @param string|array $replyTo
     * @param string|null $name nama tampilan bila $replyTo berupa satu alamat (kompatibel dengan pemanggilan lama)
     */
    public function setReplyTo($replyTo, $name = null)
    {
        if (is_string($replyTo) && $name !== null && $name !== '') {
            $replyTo = [$replyTo => $name];
        }
        $this->_replyTo = self::toArray($replyTo);
        return $this;
    }

    public function getCc()
    {
        return $this->_cc;
    }

    public function setCc($cc)
    {
        $this->_cc = self::toArray($cc);
        return $this;
    }

    public function getBcc()
    {
        return $this->_bcc;
    }

    public function setBcc($bcc)
    {
        $this->_bcc = self::toArray($bcc);
        return $this;
    }

    public function getSubject()
    {
        return $this->_subject;
    }

    public function setSubject($subject)
    {
        $this->_subject = $subject;
        return $this;
    }

    public function getTextBody()
    {
        return $this->_textBody;
    }

    public function setTextBody($text)
    {
        $this->_textBody = $text;
        return $this;
    }

    public function getHtmlBody()
    {
        return $this->_htmlBody;
    }

    public function setHtmlBody($html)
    {
        $this->_htmlBody = $html;
        return $this;
    }

    /**
     * Header tambahan. Graph hanya menerima header berawalan `X-` (internetMessageHeaders).
     */
    public function addHeader($name, $value)
    {
        $this->_headers[] = ['name' => $name, 'value' => (string) $value];
        return $this;
    }

    public function getHeaders()
    {
        return $this->_headers;
    }

    /**
     * Daftar lampiran: tiap elemen berisi `name`, `type`, `inline`, `contentId`,
     * serta `path` (lampiran file) atau `content` (lampiran isi).
     */
    public function getAttachments()
    {
        return $this->_attachments;
    }

    /**
     * Opsi: `fileName`, `contentType`.
     */
    public function attach($fileName, array $options = [])
    {
        $this->_attachments[] = [
            'path' => $fileName,
            'name' => $options['fileName'] ?? basename($fileName),
            'type' => $options['contentType'] ?? self::detectMime($fileName),
            'inline' => false,
            'contentId' => null,
        ];
        return $this;
    }

    /**
     * Opsi: `fileName`, `contentType`. Bentuk lama `attachContent($isi, $namaFile, $opsi)` tetap didukung.
     */
    public function attachContent($content, $options = [], $legacyOptions = [])
    {
        if (is_string($options)) {
            $legacyOptions['fileName'] = $options;
            $options = $legacyOptions;
        }
        $this->_attachments[] = [
            'content' => $content,
            'name' => $options['fileName'] ?? 'attachment',
            'type' => $options['contentType'] ?? 'application/octet-stream',
            'inline' => false,
            'contentId' => null,
        ];
        return $this;
    }

    /**
     * @return string `cid:...` untuk dipakai di `<img src="...">`
     */
    public function embed($fileName, array $options = [])
    {
        $cid = self::newContentId();
        $this->_attachments[] = [
            'path' => $fileName,
            'name' => $options['fileName'] ?? basename($fileName),
            'type' => $options['contentType'] ?? self::detectMime($fileName),
            'inline' => true,
            'contentId' => $cid,
        ];
        return 'cid:' . $cid;
    }

    /**
     * @return string `cid:...` untuk dipakai di `<img src="...">`
     */
    public function embedContent($content, array $options = [])
    {
        $cid = self::newContentId();
        $this->_attachments[] = [
            'content' => $content,
            'name' => $options['fileName'] ?? $cid,
            'type' => $options['contentType'] ?? 'application/octet-stream',
            'inline' => true,
            'contentId' => $cid,
        ];
        return 'cid:' . $cid;
    }

    /**
     * Ringkasan pesan yang mudah dibaca (dipakai `useFileTransport`). Isi lampiran tidak ditulis.
     */
    public function toString()
    {
        $lines = [];
        $lines[] = 'From: ' . self::formatHeaderAddresses(self::toArray($this->_from));
        $lines[] = 'To: ' . self::formatHeaderAddresses($this->_to);
        if ($this->_cc) {
            $lines[] = 'Cc: ' . self::formatHeaderAddresses($this->_cc);
        }
        if ($this->_bcc) {
            $lines[] = 'Bcc: ' . self::formatHeaderAddresses($this->_bcc);
        }
        if ($this->_replyTo) {
            $lines[] = 'Reply-To: ' . self::formatHeaderAddresses($this->_replyTo);
        }
        $lines[] = 'Subject: ' . $this->_subject;
        foreach ($this->_headers as $header) {
            $lines[] = $header['name'] . ': ' . $header['value'];
        }
        foreach ($this->_attachments as $attachment) {
            $lines[] = 'X-Attachment: ' . $attachment['name'] . ' (' . $attachment['type'] . ($attachment['inline'] ? ', inline' : '') . ')';
        }
        $lines[] = 'Content-Type: ' . ($this->_htmlBody !== null ? 'text/html' : 'text/plain') . '; charset=' . $this->_charset;
        $lines[] = '';
        $lines[] = (string) ($this->_htmlBody ?? $this->_textBody);

        return implode("\r\n", $lines);
    }

    /**
     * Ubah format alamat Yii menjadi daftar `['address' => ..., 'name' => ...]`.
     * Alamat kosong dibuang; string berisi koma dipecah.
     *
     * @param string|array|null $addresses
     * @return array<int, array{address: string, name: string|null}>
     */
    public static function normalizeAddresses($addresses)
    {
        $result = [];
        foreach (self::toArray($addresses) as $key => $value) {
            if (is_int($key)) {
                $address = $value;
                $name = null;
            } else {
                $address = $key;
                $name = ($value === null || $value === '') ? null : (string) $value;
            }
            foreach (explode(',', (string) $address) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $result[] = ['address' => $part, 'name' => $name];
                }
            }
        }
        return $result;
    }

    private static function toArray($value)
    {
        if ($value === null || $value === '' || $value === false) {
            return [];
        }
        return is_array($value) ? $value : [$value];
    }

    private static function formatHeaderAddresses($addresses)
    {
        $parts = [];
        foreach (self::normalizeAddresses($addresses) as $item) {
            $parts[] = $item['name'] !== null ? $item['name'] . ' <' . $item['address'] . '>' : $item['address'];
        }
        return implode(', ', $parts);
    }

    private static function detectMime($fileName)
    {
        $type = is_file($fileName) && function_exists('mime_content_type') ? @mime_content_type($fileName) : false;
        return $type ?: 'application/octet-stream';
    }

    private static function newContentId()
    {
        return bin2hex(random_bytes(8)) . '@graph-mailer';
    }
}
