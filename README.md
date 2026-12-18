# Yii2 Graph Mailer

Komponen mailer Yii2 yang mengirim email lewat Microsoft Graph API [sendMail](https://learn.microsoft.com/en-us/graph/api/user-sendmail?view=graph-rest-1.0&tabs=http).

Sejak v1.0, `GraphMailer` adalah turunan `yii\mail\BaseMailer`. Artinya ia bisa langsung menggantikan `yii\symfonymailer\Mailer` sebagai komponen `mailer` tanpa mengubah kode pengirim:

* `compose('view', $params)`, `compose(['html' => 'view', 'text' => 'view-text'])`, `viewPath`, `htmlLayout`/`textLayout`, `view` (kelas View khusus);
* format alamat Yii: `'a@b.com'`, `['a@b.com', 'c@d.com']`, `['a@b.com' => 'Nama']`, juga string berisi koma;
* `attach()`, `attachContent()`, `embed()`, `embedContent()` (gambar inline `cid:`);
* `useFileTransport` (pesan disimpan ke `@runtime/mail`, tanpa HTTP), `sendMultiple()`, event `beforeSend`/`afterSend`.

## Instalasi

```bash
composer require humaninitiative/yii2-graph-mailer:"^1.0"
```

Paket ini tidak lagi bergantung pada `humaninitiative/msgraph`; token diminta langsung dengan Guzzle 7.

## Register App di Azure / Entra

1. Login ke [Portal Azure](https://portal.azure.com) atau [Entra Admin](https://entra.microsoft.com).
2. **App registrations** > **New registration**. Pilih "Accounts in this organizational directory only".
3. Simpan **Application (client) ID** dan **Directory (tenant) ID**.
4. **Certificates & secrets** > **New client secret**. Salin **Value** (hanya tampil sekali).
5. **API permissions** > **Add a permission** > **Microsoft Graph** > **Application permissions** > centang **`Mail.Send`** > **Grant admin consent**.
6. Disarankan: batasi aplikasi hanya ke mailbox pengirim dengan [Application Access Policy / RBAC for Applications](https://learn.microsoft.com/en-us/graph/auth-limit-mailbox-access), karena `Mail.Send` tanpa batasan bisa mengirim atas nama mailbox mana pun.

## Konfigurasi

`.env`:

```
OUTLOOK_TENANT_ID=
OUTLOOK_CLIENT_ID=
OUTLOOK_CLIENT_SECRET=
OUTLOOK_EMAIL=
```

`config/web.php` dan `config/console.php`:

```php
'components' => [
    'mailer' => [
        'class' => 'humaninitiative\graph\mailer\GraphMailer',
        'tenantId' => getenv('OUTLOOK_TENANT_ID'),
        'clientId' => getenv('OUTLOOK_CLIENT_ID'),
        'clientSecret' => getenv('OUTLOOK_CLIENT_SECRET'),
        'email' => getenv('OUTLOOK_EMAIL'),   // mailbox pengirim
        'forceSender' => true,                // lihat di bawah
        // opsional:
        // 'viewPath' => '@app/mail',
        // 'view' => ['class' => 'app\components\web\ViewMail'],
        // 'useFileTransport' => YII_ENV_DEV,
        // 'saveToSentItems' => true,
        // 'throwOnError' => false,
        // 'cache' => 'cache',               // cache token; false = tanpa cache
        // 'timeout' => 30,
    ],
],
```

Opsi penting:

| Properti | Default | Keterangan |
|---|---|---|
| `forceSender` | `false` | `true`: alamat From selalu diganti dengan `email` (nama tampilan dari `setFrom()` tetap dipakai). Pakai bila aplikasi memanggil `setFrom()` dengan alamat lain dan mailbox tidak punya izin *Send As*; tanpa izin itu Graph menolak (`ErrorSendAsDenied`). |
| `throwOnError` | `false` | `false`: kegagalan Graph dicatat ke log (`Yii::error`) dan `send()` mengembalikan `false`, sama seperti mailer Yii lain. `true`: melempar `GraphMailerException`. |
| `cache` | `'cache'` | Token disimpan di komponen cache aplikasi (bila ada), dengan kunci per tenant + client, jadi aman bila beberapa aplikasi berbagi Redis. |
| `saveToSentItems` | `true` | Simpan salinan di Sent Items mailbox. |

Kredensial **tidak** divalidasi saat aplikasi boot, supaya tes dan perintah konsol tanpa `.env` lengkap tetap jalan. Mengirim tanpa kredensial melempar `InvalidConfigException` yang menyebut properti yang kosong.

Token yang ditolak (HTTP 401) diminta ulang sekali secara otomatis.

Batas Graph: ukuran total pesan termasuk lampiran sekitar 3–4 MB per permintaan `sendMail`.

## Contoh

```php
Yii::$app->mailer->compose('register-success', ['model' => $model])
    ->setFrom(['hive@example.org' => 'Human Initiative - HIVE'])
    ->setTo($model->email)
    ->setCc(['admin@example.org' => 'Admin'])
    ->setReplyTo('cs@example.org')
    ->setSubject('Pendaftaran berhasil')
    ->attach($file->tempName, ['fileName' => $file->name])
    ->send();
```

## API HTTP (opsional)

Untuk dipakai aplikasi lain:

```php
'as access' => [
    'allowActions' => ['email/send'],
],
'controllerMap' => [
    'email' => [
        'class' => 'humaninitiative\graph\mailer\controllers\EmailController',
        // 'mailerComponent' => 'mailer', // default: graphMailer bila ada, selain itu mailer
    ],
],
```

Peringatan: endpoint ini tidak punya autentikasi sendiri. Jangan dibuka ke publik tanpa pembatasan (misalnya filter IP atau token).

## Upgrade dari 0.x (`dev-master`)

* Komponen boleh tetap bernama `graphMailer`, atau dipasang sebagai `mailer`.
* `send()` kini mengembalikan `false` saat gagal (sebelumnya melempar `\Exception`). Set `'throwOnError' => true` untuk perilaku lama.
* `setFrom(['alamat' => 'Nama'])` kini benar (sebelumnya nama terkirim sebagai alamat).
* View dicari seperti mailer Yii: `compose('x')` memakai `viewPath/x.php` dengan layout `layouts/html`. Akhiran `-html.php` tidak lagi dicari otomatis.
* `humaninitiative/msgraph` tidak lagi ikut terpasang. Bila aplikasi memakainya langsung, tambahkan ke `composer.json` aplikasi.

## Tes

```bash
composer install
vendor/bin/phpunit
```
