<?php

namespace humaninitiative\graph\mailer\tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use humaninitiative\graph\mailer\GraphMailer;
use humaninitiative\graph\mailer\GraphMailerException;
use humaninitiative\graph\mailer\GraphMessage;
use humaninitiative\graph\mailer\tests\views\MarkerView;
use PHPUnit\Framework\TestCase;
use Yii;
use yii\base\InvalidConfigException;
use yii\caching\ArrayCache;
use yii\console\Application;
use yii\log\Logger;
use yii\mail\MailerInterface;

class GraphMailerTest extends TestCase
{
    /** @var array */
    private $history;
    /** @var MockHandler */
    private $mock;
    /** @var string */
    private $runtime;

    protected function setUp(): void
    {
        $this->runtime = sys_get_temp_dir() . '/graph-mailer-test-' . bin2hex(random_bytes(4));
        mkdir($this->runtime, 0777, true);
        new Application([
            'id' => 'graph-mailer-test',
            'basePath' => __DIR__,
            'runtimePath' => $this->runtime,
            'components' => [
                'cache' => ArrayCache::class,
            ],
        ]);
        Yii::setAlias('@app', __DIR__);
        Yii::setLogger(new Logger());
        $this->history = [];
        $this->mock = new MockHandler();
    }

    protected function tearDown(): void
    {
        Yii::$app = null;
        $this->removeDir($this->runtime);
    }

    private function mailer(array $config = [])
    {
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        return new GraphMailer(array_merge([
            'tenantId' => 'tenant-1',
            'clientId' => 'client-1',
            'clientSecret' => 'secret-1',
            'email' => 'notif@example.org',
            'viewPath' => __DIR__ . '/views',
            'httpClient' => new Client(['handler' => $stack]),
        ], $config));
    }

    private function queueToken($token = 'tok-1', $expires = 3599)
    {
        $this->mock->append(new Response(200, [], json_encode(['access_token' => $token, 'expires_in' => $expires])));
    }

    private function sentPayload($index)
    {
        return json_decode((string) $this->history[$index]['request']->getBody(), true);
    }

    public function testIsYiiMailer()
    {
        $mailer = $this->mailer();
        $this->assertInstanceOf(MailerInterface::class, $mailer);
        $this->assertInstanceOf(GraphMessage::class, $mailer->compose());
    }

    public function testBootWithoutCredentialsDoesNotThrow()
    {
        $mailer = new GraphMailer(['tenantId' => '', 'clientId' => false, 'clientSecret' => null, 'email' => '']);
        $this->assertInstanceOf(GraphMessage::class, $mailer->compose());
    }

    public function testSendWithoutCredentialsThrowsInvalidConfig()
    {
        $mailer = $this->mailer(['clientSecret' => '']);
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('clientSecret');
        $mailer->compose()->setTo('a@example.org')->setSubject('x')->setHtmlBody('y')->send();
    }

    public function testSendsYiiAddressFormatsWithNames()
    {
        $this->queueToken();
        $this->mock->append(new Response(202));
        $mailer = $this->mailer();

        $ok = $mailer->compose()
            ->setFrom(['hive@example.org' => 'Human Initiative - HIVE'])
            ->setTo(['a@example.org' => 'Andi', 'b@example.org'])
            ->setCc('c@example.org, d@example.org')
            ->setBcc(['e@example.org'])
            ->setReplyTo('r@example.org', 'Admin')
            ->setSubject('Subjek')
            ->setHtmlBody('<p>isi</p>')
            ->send();

        $this->assertTrue($ok);
        $this->assertCount(2, $this->history);

        $tokenRequest = $this->history[0]['request'];
        $this->assertSame('https://login.microsoftonline.com/tenant-1/oauth2/v2.0/token', (string) $tokenRequest->getUri());
        parse_str((string) $tokenRequest->getBody(), $form);
        $this->assertSame('client_credentials', $form['grant_type']);
        $this->assertSame('https://graph.microsoft.com/.default', $form['scope']);

        $sendRequest = $this->history[1]['request'];
        $this->assertSame('https://graph.microsoft.com/v1.0/users/notif%40example.org/sendMail', (string) $sendRequest->getUri());
        $this->assertSame('Bearer tok-1', $sendRequest->getHeaderLine('Authorization'));

        $m = $this->sentPayload(1)['message'];
        $this->assertSame('Subjek', $m['subject']);
        $this->assertSame(['contentType' => 'HTML', 'content' => '<p>isi</p>'], $m['body']);
        $this->assertSame([
            ['emailAddress' => ['address' => 'a@example.org', 'name' => 'Andi']],
            ['emailAddress' => ['address' => 'b@example.org']],
        ], $m['toRecipients']);
        $this->assertSame([
            ['emailAddress' => ['address' => 'c@example.org']],
            ['emailAddress' => ['address' => 'd@example.org']],
        ], $m['ccRecipients']);
        $this->assertSame([['emailAddress' => ['address' => 'e@example.org']]], $m['bccRecipients']);
        $this->assertSame([['emailAddress' => ['address' => 'r@example.org', 'name' => 'Admin']]], $m['replyTo']);
        $this->assertSame(['emailAddress' => ['address' => 'hive@example.org', 'name' => 'Human Initiative - HIVE']], $m['from']);
        $this->assertTrue($this->sentPayload(1)['saveToSentItems']);
    }

    public function testForceSenderKeepsDisplayName()
    {
        $this->queueToken();
        $this->mock->append(new Response(202));
        $this->mailer(['forceSender' => true])->compose()
            ->setFrom(['intranet@other.org' => 'Intranet'])
            ->setTo('a@example.org')->setSubject('s')->setHtmlBody('b')->send();

        $this->assertSame(
            ['emailAddress' => ['address' => 'notif@example.org', 'name' => 'Intranet']],
            $this->sentPayload(1)['message']['from']
        );
    }

    public function testDefaultFromIsMailbox()
    {
        $this->queueToken();
        $this->mock->append(new Response(202));
        $this->mailer()->compose()->setTo('a@example.org')->setSubject('s')->setTextBody('teks')->send();

        $m = $this->sentPayload(1)['message'];
        $this->assertSame(['emailAddress' => ['address' => 'notif@example.org']], $m['from']);
        $this->assertSame(['contentType' => 'Text', 'content' => 'teks'], $m['body']);
    }

    public function testComposeStringViewUsesLayoutAndCustomViewClass()
    {
        $this->queueToken();
        $this->mock->append(new Response(202));
        $mailer = $this->mailer(['view' => ['class' => MarkerView::class]]);
        $message = $mailer->compose('hello', ['name' => 'Budi <b>']);

        $this->assertStringContainsString('<html><body>', $message->getHtmlBody());
        $this->assertStringContainsString('Halo Budi &lt;b&gt;', $message->getHtmlBody());
        $this->assertStringContainsString('[marker]', $message->getHtmlBody());
        $this->assertTrue($message->setTo('a@example.org')->send());
    }

    public function testViewPathFromConfigIsUsed()
    {
        $this->assertSame(__DIR__ . '/views', $this->mailer()->getViewPath());
        $this->assertSame(Yii::getAlias('@app/mail'), (new GraphMailer())->getViewPath());
    }

    public function testComposeArrayViews()
    {
        $message = $this->mailer()->compose(['html' => 'hello', 'text' => 'hello-text'], ['name' => 'Sari']);
        $this->assertStringContainsString('<p>Halo Sari</p>', $message->getHtmlBody());
        $this->assertStringContainsString('Halo Sari', $message->getTextBody());
        $this->assertStringNotContainsString('<p>', $message->getTextBody());
    }

    public function testAttachmentsAndEmbeds()
    {
        $file = $this->runtime . '/laporan.txt';
        file_put_contents($file, 'isi laporan');
        $this->queueToken();
        $this->mock->append(new Response(202));

        $message = $this->mailer()->compose()->setTo('a@example.org')->setSubject('s');
        $cid = $message->embedContent('PNGDATA', ['fileName' => 'logo.png', 'contentType' => 'image/png']);
        $message->setHtmlBody('<img src="' . $cid . '">')
            ->attach($file, ['fileName' => 'Laporan.txt'])
            ->attachContent('a,b', ['fileName' => 'data.csv', 'contentType' => 'text/csv'])
            ->attachContent('lama', 'lama.txt', ['contentType' => 'text/plain']);
        $this->assertTrue($message->send());

        $attachments = $this->sentPayload(1)['message']['attachments'];
        $this->assertCount(4, $attachments);
        $this->assertTrue($attachments[0]['isInline']);
        $this->assertSame(substr($cid, 4), $attachments[0]['contentId']);
        $this->assertSame('image/png', $attachments[0]['contentType']);
        $this->assertSame(['Laporan.txt', base64_encode('isi laporan')], [$attachments[1]['name'], $attachments[1]['contentBytes']]);
        $this->assertArrayNotHasKey('isInline', $attachments[1]);
        $this->assertSame(['data.csv', 'text/csv', base64_encode('a,b')], [$attachments[2]['name'], $attachments[2]['contentType'], $attachments[2]['contentBytes']]);
        $this->assertSame(['lama.txt', 'text/plain'], [$attachments[3]['name'], $attachments[3]['contentType']]);
    }

    public function testTokenIsCachedPerTenantAndClient()
    {
        $this->queueToken('tok-a');
        $this->mock->append(new Response(202), new Response(202));
        $mailer = $this->mailer();
        $mailer->compose()->setTo('a@example.org')->setSubject('1')->setHtmlBody('x')->send();

        // Instance baru (request berikutnya) memakai token dari cache aplikasi.
        $mailer2 = $this->mailer();
        $mailer2->compose()->setTo('a@example.org')->setSubject('2')->setHtmlBody('x')->send();
        $this->assertCount(3, $this->history);
        $this->assertSame('Bearer tok-a', $this->history[2]['request']->getHeaderLine('Authorization'));

        // Aplikasi lain (client berbeda) di cache yang sama tidak memakai token itu.
        $this->queueToken('tok-b');
        $this->mock->append(new Response(202));
        $this->mailer(['clientId' => 'client-2'])->compose()->setTo('a@example.org')->setSubject('3')->setHtmlBody('x')->send();
        $this->assertSame('Bearer tok-b', $this->history[4]['request']->getHeaderLine('Authorization'));
    }

    public function testRetriesOnceWithNewTokenAfter401()
    {
        $this->queueToken('lama');
        $this->mock->append(new Response(401));
        $this->queueToken('baru');
        $this->mock->append(new Response(202));

        $this->assertTrue($this->mailer()->compose()->setTo('a@example.org')->setSubject('s')->setHtmlBody('b')->send());
        $this->assertSame('Bearer baru', $this->history[3]['request']->getHeaderLine('Authorization'));
    }

    public function testGraphErrorReturnsFalseAndLogs()
    {
        $this->queueToken();
        $this->mock->append(new Response(403, [], json_encode(['error' => ['code' => 'ErrorSendAsDenied', 'message' => 'denied']])));

        $this->assertFalse($this->mailer()->compose()->setTo('a@example.org')->setSubject('s')->setHtmlBody('b')->send());
        $messages = array_column(Yii::getLogger()->messages, 0);
        $this->assertNotEmpty(array_filter($messages, function ($m) {
            return is_string($m) && strpos($m, 'ErrorSendAsDenied') !== false;
        }));
    }

    public function testTokenFailureDoesNotLeakResponseBody()
    {
        $this->mock->append(new Response(401, [], json_encode(['error' => 'invalid_client', 'error_description' => 'AADSTS7000215 secret-detail'])));
        $mailer = $this->mailer(['throwOnError' => true]);

        try {
            $mailer->compose()->setTo('a@example.org')->setSubject('s')->setHtmlBody('b')->send();
            $this->fail('Exception expected');
        } catch (GraphMailerException $e) {
            $this->assertStringContainsString('invalid_client', $e->getMessage());
            $this->assertStringNotContainsString('secret-detail', $e->getMessage());
        }
    }

    public function testNoRecipientsReturnsFalse()
    {
        $this->assertFalse($this->mailer()->compose()->setSubject('s')->setHtmlBody('b')->send());
        $this->assertCount(0, $this->history);
    }

    public function testUseFileTransportWritesFileWithoutHttp()
    {
        $mailer = $this->mailer(['useFileTransport' => true, 'fileTransportPath' => $this->runtime . '/mail']);
        $this->assertTrue($mailer->compose()
            ->setFrom(['x@example.org' => 'X'])->setTo('a@example.org')->setSubject('Uji')->setHtmlBody('<b>hai</b>')->send());

        $this->assertCount(0, $this->history);
        $files = glob($this->runtime . '/mail/*.eml');
        $this->assertCount(1, $files);
        $content = file_get_contents($files[0]);
        $this->assertStringContainsString('From: X <x@example.org>', $content);
        $this->assertStringContainsString('Subject: Uji', $content);
    }

    public function testLegacyMessageApi()
    {
        $mailer = $this->mailer();
        $message = new GraphMessage($mailer);
        $message->setTo('a@example.org')->setSubject('s')->setHtmlBody('b');
        $this->assertSame(['a@example.org'], $message->to);
        $this->assertSame('s', $message->subject);
        $this->assertSame('b', $message->htmlBody);
        $this->assertSame($mailer, $message->mailer);
    }

    private function removeDir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
