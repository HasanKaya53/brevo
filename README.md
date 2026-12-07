# Brevo Pazarlama İzinleri Senkronizasyonu (PHP)

Tek sınıf (`BrevoIntegration`) üzerinden **HostBill / MySQL** pazarlama izin tabloları ile **Brevo API v3** arasında çift yönlü, zaman damgası bazlı senkronizasyon aracı. Harici paket/Composer bağımlılığı gerektirmez (saf PHP 8.3+, `PDO`, `cURL`).

## Özellikler

- **Çift yönlü zaman damgası senkronizasyonu (`modifiedAt` vs `updated_at`)**: İzinler farklıysa son güncelleme yapan taraf kazanır.
- **Liste bazlı eşleştirme**:
  - `email_campaign` ↔ Brevo Liste `43` (`SH Guncel`)
  - `email_newsletter` ↔ Brevo Liste `51` (`Sh Aylık Bülten`)
  - Diğer Brevo listelerine dokunulmaz.
- **Blacklist yönetimi**:
  - Brevo'da `emailBlacklisted = true` ise (ve Brevo daha güncelse) lokal e-posta izinleri `0` yapılır (`gsm_*` alanları korunur).
  - Lokal sistem daha güncel olup tekrar izin verirse `PUT /contacts/{email}` ile `emailBlacklisted = false` yapılır ve ilgili listeye eklenir.
- **Toplu (Bulk) API kullanımı**:
  - Okuma: `GET /contacts?limit=1000` (sayfalı)
  - Liste ekleme/çıkarma: `POST /contacts/lists/{listId}/contacts/add` ve `/remove` (150'şerli paketler)
  - Yeni kişiler: `POST /contacts/import` (tekilse `POST /contacts`)
  - `429 Too Many Requests` için otomatik tekrar deneme (retry).
- **Tam denetim logu**: Tüm değişiklikler `custom_user_marketing_permissions_log` tablosuna (`brevo_to_local`, `local_to_brevo_list`, `local_to_brevo_unblacklist`, `local_to_brevo_create`) kaydedilir; `brevo_sync_date` kolonu `updated_at` değerini bozmadan güncellenir.
- **Canlı ortam güvenlik korumaları**:
  - `dry_run` / `dry_run_db` modları
  - `allowed_write_emails` whitelist kilidi (sadece izin verilen test maillerine yazma)
  - Sıfır yazma ile Excel uyumlu (UTF-8 BOM) CSV projeksiyonu (`projectBulkToCsv`)

## Proje Yapısı

```text
.
├── Dockerfile
├── docker-compose.yml
├── nginx/default.conf
└── src/
    ├── BrevoIntegration.php   # Ana entegrasyon sınıfı (tek dosya, taşınabilir)
    ├── schema.sql             # Test ortamı tabloları
    └── public/index.php       # Senaryo testleri & canlı cron şablonları
```

## Kurulum & Yapılandırma

1. Test ortamı için `src/schema.sql` dosyasını MySQL veritabanına yükleyin.
2. API anahtarını ortam değişkeni (`BREVO_API_KEY`) olarak tanımlayın veya constructor üzerinden geçin:

```php
$brevo = new BrevoIntegration([
    'api_key'              => getenv('BREVO_API_KEY'),
    'pdo'                  => $db, // Mevcut PDO bağlantısı (örn. HostBill)
    'dry_run'              => false,
    'dry_run_db'           => false,
    'allowed_write_emails' => [], // Testte yalnızca test mailleri; canlıda []
    'local_timezone'       => 'Europe/Istanbul', // DB UTC ise 'UTC'
    'tables' => [
        'users'           => 'hb_client_details',
        'permissions'     => 'custom_user_marketing_permissions',
        'permissions_log' => 'custom_user_marketing_permissions_log',
    ],
    'mapping' => [
        'lists' => [
            'email_campaign'   => 43,
            'email_newsletter' => 51,
        ],
    ],
]);
```

## Kullanım

### 1) Canlıya Almadan Önce Değişiklik Projeksiyonu (CSV — Sıfır Yazma)

```php
// 4. parametre true => sadece değişecek kayıtları yazar (Brevo ve DB'ye yazmaz)
$result = $brevo->projectBulkToCsv(__DIR__ . '/projection.csv', null, ';', true);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
```

### 2) Tek veya Seçili Test Mailleri ile Senkronizasyon

```php
echo $brevo->renderReport($brevo->syncSingleEmail('ornek@domain.com'));
// veya çoklu:
echo $brevo->renderReport($brevo->syncEmails(['mail1@domain.com', 'mail2@domain.com']));
```

### 3) Günlük Canlı Cron

```php
echo $brevo->renderReport($brevo->syncBulk());
```

Crontab örneği (her gece 04:00):
```cron
0 4 * * * /usr/bin/php /proje/yolu/brevo_cron.php >> /var/log/brevo_sync.log 2>&1
```

## Güvenlik Notu

GitHub'a yüklemeden önce `src/BrevoIntegration.php` içindeki `$apiKey` alanını boş bırakıp anahtarı `BREVO_API_KEY` ortam değişkeninden veya dış config dosyasından vermeniz önerilir.
