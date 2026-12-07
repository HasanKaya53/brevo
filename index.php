<?php

declare(strict_types=1);

require_once __DIR__ . '/../BrevoIntegration.php';

header('Content-Type: text/plain; charset=utf-8');

$testEmails = [
    'hasankayaaa53@gmail.com',
    'yazilim@sh.com.tr',
    'urunyonetimi@sh.com.tr',
    'hasan.kaya@sh.com.tr',
    'gokay.tuncer@sh.com.tr',
];

$brevo = new BrevoIntegration([
    'allowed_write_emails' => $testEmails,
]);

// Test edeceğin ana kullanıcı (users.id = 1)
$email  = 'hasankayaaa53@gmail.com';
$userId = 1;


/**
 * =========================================================================
 * SENARYO 1: Çapraz liste güncelleme (Lokal -> Brevo)
 * Brevo'da 43 var, 51 yok. Lokalde 43=0, 51=1 kaydet.
 * Beklenen: Brevo'da 43'ten çıkar, 51'e eklenir. Log: local_to_brevo_list
 * =========================================================================
 */

/*$brevo->setEmailBlacklisted($email, false);
$brevo->addContactsToList(43, [$email]);
$brevo->removeContactsFromList(51, [$email]);
sleep(2);

$brevo->saveUserPermission($userId, [
    'email_campaign'    => 0,
    'email_newsletter'  => 1,
    'gsm_campaign_sms'  => 1,
    'gsm_campaign_call' => 1,
]);

echo $brevo->renderReport($brevo->syncSingleEmail($email));
echo "\n--- BREVO KONTROL ---\n";
echo json_encode($brevo->getContact($email)['data']['listIds'] ?? [], JSON_UNESCAPED_UNICODE) . "\n";*/



/**
 * =========================================================================
 * SENARYO 2: Blacklist kaldırma (Lokal -> Brevo)
 * Brevo'da emailBlacklisted=true yap, sonra lokalde izin ver (1, 1).
 * Beklenen: emailBlacklisted=false olur, 43 & 51 eklenir. Log: local_to_brevo_unblacklist
 * =========================================================================
 */

/*$brevo->setEmailBlacklisted($email, true);
sleep(2);

$brevo->saveUserPermission($userId, [
    'email_campaign'    => 1,
    'email_newsletter'  => 1,
    'gsm_campaign_sms'  => 1,
    'gsm_campaign_call' => 1,
]);

echo $brevo->renderReport($brevo->syncSingleEmail($email));
echo "\n--- BREVO KONTROL ---\n";
$c = $brevo->getContact($email)['data'] ?? [];
echo json_encode([
    'emailBlacklisted' => $c['emailBlacklisted'] ?? null,
    'listIds'          => $c['listIds'] ?? [],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";*/



/**
 * =========================================================================
 * SENARYO 3: Brevo'dan blacklist / unsubscribe (Brevo -> Lokal)
 * Lokalde 1,1 + gsm=1 olsun. Sonra Brevo'da emailBlacklisted=true yap.
 * Beklenen: Lokalde campaign=0, newsletter=0 olur; gsm_*=1 korunur. Log: brevo_to_local
 * =========================================================================
 */

/*$brevo->saveUserPermission($userId, [
    'email_campaign'    => 1,
    'email_newsletter'  => 1,
    'gsm_campaign_sms'  => 1,
    'gsm_campaign_call' => 1,
]);
sleep(2);

$brevo->setEmailBlacklisted($email, true);

echo $brevo->renderReport($brevo->syncSingleEmail($email));
echo "\n--- LOKAL DB KONTROL ---\n";
echo json_encode($brevo->getUserPermission($userId), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";*/



/**
 * =========================================================================
 * SENARYO 4: Tek listeden çıkma (Brevo -> Lokal)
 * İki tarafta da 43 ve 51 aktif olsun. Sonra Brevo'da SADECE 43'ten çıkar.
 * Beklenen: Lokalde sadece email_campaign=0 olur, email_newsletter=1 kalır. Log: brevo_to_local
 * =========================================================================
 */

/*$brevo->setEmailBlacklisted($email, false);
$brevo->addContactsToList(43, [$email]);
$brevo->addContactsToList(51, [$email]);
$brevo->saveUserPermission($userId, [
    'email_campaign'    => 1,
    'email_newsletter'  => 1,
    'gsm_campaign_sms'  => 1,
    'gsm_campaign_call' => 1,
]);
sleep(2);

$brevo->removeContactsFromList(43, [$email]);

echo $brevo->renderReport($brevo->syncSingleEmail($email));
echo "\n--- LOKAL DB KONTROL ---\n";
echo json_encode($brevo->getUserPermission($userId), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
*/


/**
 * =========================================================================
 * SENARYO 5: Brevo'da hiç olmayan kullanıcı (izinli -> yeni kayıt aç)
 * Not: $yeniMail adresini users tablosuna (id=$yeniUserId) ve $testEmails'e ekle.
 * Beklenen: Brevo'da yeni kişi oluşur, 43'e eklenir. Log: local_to_brevo_create
 * =========================================================================
 */

/*

$yeniUserId = 6;
$yeniMail   = 'yeni_test_izinli@sh.com.tr';

$brevo->saveUserPermission($yeniUserId, [
    'email_campaign'    => 1,
    'email_newsletter'  => 0,
]);

echo $brevo->renderReport($brevo->syncSingleEmail($yeniMail));
echo "\n--- BREVO KONTROL ---\n";
echo json_encode($brevo->getContact($yeniMail), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

*/

/**
 * =========================================================================
 * SENARYO 6: Brevo'da hiç olmayan kullanıcı (izinsiz -> pas geç)
 * Not: $izinsizMail adresini users tablosuna (id=$izinsizUserId) ekle.
 * Beklenen: Brevo'ya kayıt ATILMAZ (noop_not_in_brevo), sadece brevo_sync_date dolar.
 * =========================================================================
 */

/*
$izinsizUserId = 6;
$izinsizMail   = 'yeni_test_izinsiz@sh.com.tr';

$brevo->saveUserPermission($izinsizUserId, [
    'email_campaign'    => 0,
    'email_newsletter'  => 0,
]);

echo $brevo->renderReport($brevo->syncSingleEmail($izinsizMail));
*/


/**
 * =========================================================================
 * SENARYO 7: Üst üste 2 kez çalıştırma (Ping-Pong testi)
 * Beklenen: 2. çalıştırmada 0 değişiklik, 0 Brevo isteği, 0 yeni log (tümü Eşit).
 * =========================================================================
 */
/*
echo "=== 1. ÇALIŞTIRMA ===\n";
echo $brevo->renderReport($brevo->syncEmails($testEmails));

sleep(2);

echo "\n=== 2. ÇALIŞTIRMA (0 DEĞİŞİKLİK OLMALI) ===\n";
echo $brevo->renderReport($brevo->syncEmails($testEmails));
*/


/**
 * =========================================================================
 * CANLIYA ALMADAN ÖNCE — PROJEKSİYON CSV (Brevo & DB'ye KESİNLİKLE YAZMAZ)
 * Yalnızca değişiklik olacak kayıtları Excel uyumlu CSV'ye döker.
 * =========================================================================
 */
/*
ini_set('memory_limit', '512M');

$prodPreview = new BrevoIntegration([
    'pdo'            => $db, // HostBill mevcut PDO (lokalde test ediyorsan bu satırı kaldır)
    'local_timezone' => 'Europe/Istanbul', // DB UTC ise 'UTC' yap
    'tables' => [
        'users'           => 'hb_client_details', // Lokalde 'users'
        'permissions'     => 'custom_user_marketing_permissions',
        'permissions_log' => 'custom_user_marketing_permissions_log',
    ],
]);

$csvPath = __DIR__ . '/brevo_degisiklik_projeksiyonu_' . date('Y-m-d_His') . '.csv';

// 4. parametre true => sadece değişecek satırları yazar (sıfır yazma)
echo json_encode(
    $prodPreview->projectBulkToCsv($csvPath, null, ';', true),
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
) . "\n";
*/


/**
 *
 *
 *
 * Tüm listeyi gösterir
 *
 *
 */

//echo json_encode($brevo->getLists(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);


/**
 *
 * Tüm listeyi bir jsona basar :D
 *
 */
$csvPath = __DIR__ . '/brevo_degisiklik_projeksiyonu_' . date('Y-m-d_His') . '.csv';

echo json_encode(
    $brevo->projectBulkToCsv($csvPath, null, ';', true),
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
);

/**
 * =========================================================================
 * TAMAM ARTIK — CANLIYA ALINACAK HOSTBILL GÜNLÜK CRON KODU
 * =========================================================================
 */
/*




try {
    echo '[' . date('Y-m-d H:i:s') . "] Brevo günlük senkronizasyon başladı...\n";

    $prodBrevo = new BrevoIntegration([
        'pdo'                  => $db, // HostBill mevcut PDO bağlantısı (ör. HBRegistry::db())
        'dry_run'              => false,
        'dry_run_db'           => false,
        'allowed_write_emails' => [], // BOŞ DİZİ = Tüm canlı müşteriler için yazma aktif
        'local_timezone'       => 'Europe/Istanbul', // Canlı DB UTC ise 'UTC' yap
        'tables' => [
            'users'           => 'hb_client_details',
            'permissions'     => 'custom_user_marketing_permissions',
            'permissions_log' => 'custom_user_marketing_permissions_log',
        ],
    ]);

    echo $prodBrevo->renderReport($prodBrevo->syncBulk());
    echo '[' . date('Y-m-d H:i:s') . "] Tamamlandı.\n\n";
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] HATA: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
*/
