<?php

declare(strict_types=1);

/**
 * Tek sınıf üzerinden çift yönlü (zaman damgası bazlı) Brevo v3 API & pazarlama izni senkronizasyonu.
 * Tüm varsayılan ayarlar (API key, DB, tablo ve liste eşleştirmeleri) sınıfın içindedir;
 * farklı projeye taşımak için yalnızca bu dosyayı kopyalamak yeterlidir.
 *
 * GÜVENLİK:
 * $dryRun varsayılan olarak true gelir. Bu modda Brevo'ya yalnızca GET (okuma) istekleri gider;
 * POST / PUT / PATCH / DELETE istekleri canlı ortama kesinlikle gönderilmez.
 */
class BrevoIntegration
{
    private string $apiKey = '';
    private string $baseUrl = 'https://api.brevo.com/v3';
    private bool $dryRun = false;         // true yapılırsa hiçbir yazma isteği gitmez
    private bool $dryRunDb = false;       // true yapılırsa lokal DB'ye de yazmaz

    /**
     * Canlı ortam güvenlik kilidi (Whitelist):
     * Dizi dolu olduğu sürece Brevo'ya yazma (POST/PUT/PATCH/DELETE) istekleri
     * YALNIZCA bu listedeki e-postalar için gönderilir; diğer 18.000+ canlı müşteri bloklanır.
     * Tüm canlı müşterileri açmak için [] yapılmalıdır.
     *
     * @var array<int, string>
     */
    private array $allowedWriteEmails = [
        'hasankayaaa53@gmail.com',
    ];

    private int $timeout = 30;
    private string $localTimezone = 'UTC'; // Canlı DB timezone'una göre (UTC / Europe/Istanbul)

    /**
     * Varsayılan veritabanı bağlantısı (ilk DB metodunda lazy olarak bağlanır).
     *
     * @var array{host: string, port: int, dbname: string, user: string, password: string, charset: string}
     */
    private array $dbConfig = [
        'host'     => 'mysql',
        'port'     => 3306,
        'dbname'   => 'app_db',
        'user'     => 'app_user',
        'password' => 'app_password',
        'charset'  => 'utf8mb4',
    ];

    private ?PDO $pdo = null;

    /**
     * Gerçek ortamda (örn. HostBill: hb_client_details) tablo ve kolon isimleri tek yerden güncellenebilir.
     *
     * @var array<string, string>
     */
    private array $tables = [
        'users'           => 'users',          // HostBill için: 'hb_client_details'
        'user_id_col'     => 'id',
        'user_email_col'  => 'email',
        'permissions'     => 'custom_user_marketing_permissions',
        'permissions_log' => 'custom_user_marketing_permissions_log',
    ];

    /**
     * Lokal kolon => Brevo Liste ID eşleştirmesi.
     * Yalnızca bu listedeki ID'ler senkronize edilir; diğer Brevo listelerine (örn. 49) dokunulmaz.
     *
     * @var array{lists: array<string, int|null>}
     */
    private array $mapping = [
        'lists' => [
            'email_campaign'   => 43, // SH Guncel
            'email_newsletter' => 51, // Sh Aylık Bülten
        ],
    ];

    /**
     * İsteğe bağlı override config alabilir; parametre verilmeden doğrudan new BrevoIntegration() ile çalışır.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $envApiKey = getenv('BREVO_API_KEY');
        if (isset($config['api_key'])) {
            $this->apiKey = (string) $config['api_key'];
        } elseif (is_string($envApiKey) && $envApiKey !== '') {
            $this->apiKey = $envApiKey;
        }

        if (isset($config['base_url'])) {
            $this->baseUrl = rtrim((string) $config['base_url'], '/');
        }
        if (isset($config['dry_run'])) {
            $this->dryRun = (bool) $config['dry_run'];
        }
        if (isset($config['dry_run_db'])) {
            $this->dryRunDb = (bool) $config['dry_run_db'];
        }
        if (isset($config['allowed_write_emails']) && is_array($config['allowed_write_emails'])) {
            $this->allowedWriteEmails = array_values(array_map(
                static fn ($e): string => strtolower(trim((string) $e)),
                $config['allowed_write_emails']
            ));
        }
        if (isset($config['timeout'])) {
            $this->timeout = (int) $config['timeout'];
        }
        if (isset($config['local_timezone'])) {
            $this->localTimezone = (string) $config['local_timezone'];
        }
        if (isset($config['tables']) && is_array($config['tables'])) {
            $this->tables = array_merge($this->tables, $config['tables']);
        }
        if (isset($config['mapping']) && is_array($config['mapping'])) {
            $this->mapping = array_replace_recursive($this->mapping, $config['mapping']);
        }
        if (isset($config['db']) && is_array($config['db'])) {
            $this->dbConfig = array_merge($this->dbConfig, $config['db']);
        }
        if (isset($config['pdo']) && $config['pdo'] instanceof PDO) {
            $this->pdo = $config['pdo'];
        }
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    public function isDryRunDb(): bool
    {
        return $this->dryRunDb;
    }

    // =========================================================================
    // BREVO API - SALT OKUNUR (CANLI ORTAMDA GÜVENLİ GET İSTEKLERİ)
    // =========================================================================

    public function getAccount(): array
    {
        return $this->request('GET', '/account');
    }

    public function getLists(int $limit = 50, int $offset = 0): array
    {
        return $this->request('GET', '/contacts/lists?' . http_build_query([
            'limit'  => $limit,
            'offset' => $offset,
        ]));
    }

    public function getFolders(int $limit = 50, int $offset = 0): array
    {
        return $this->request('GET', '/contacts/folders?' . http_build_query([
            'limit'  => $limit,
            'offset' => $offset,
        ]));
    }

    public function getAttributes(): array
    {
        return $this->request('GET', '/contacts/attributes');
    }

    public function getContacts(int $limit = 1000, int $offset = 0, ?string $modifiedSince = null): array
    {
        $query = [
            'limit'  => min(1000, max(1, $limit)),
            'offset' => max(0, $offset),
        ];
        if ($modifiedSince !== null && trim($modifiedSince) !== '') {
            $query['modifiedSince'] = $this->normalizeModifiedSince($modifiedSince);
        }

        return $this->request('GET', '/contacts?' . http_build_query($query));
    }

    /**
     * Brevo'daki tüm müşterileri 1000'erli sayfalar halinde çeker (salt okunur GET).
     *
     * @return array<string, mixed>
     */
    public function getAllContacts(?string $modifiedSince = null, int $maxPages = 100): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $limit       = 1000;
        $offset      = 0;
        $pages       = 0;
        $totalCount  = 0;
        $allContacts = [];

        for ($page = 0; $page < $maxPages; $page++) {
            $res = $this->getContacts($limit, $offset, $modifiedSince);
            if (!($res['ok'] ?? false)) {
                return [
                    'ok'       => false,
                    'pages'    => $pages,
                    'fetched'  => count($allContacts),
                    'error'    => $res,
                    'contacts' => $allContacts,
                ];
            }

            $pages++;
            $batch = $res['data']['contacts'] ?? [];
            $totalCount = (int) ($res['data']['count'] ?? $totalCount);

            if (empty($batch)) {
                break;
            }

            array_push($allContacts, ...$batch);

            if (count($batch) < $limit || ($totalCount > 0 && count($allContacts) >= $totalCount)) {
                break;
            }

            $offset += $limit;
        }

        return [
            'ok'       => true,
            'total'    => $totalCount,
            'fetched'  => count($allContacts),
            'pages'    => $pages,
            'contacts' => $allContacts,
        ];
    }

    public function getListContacts(int $listId, int $limit = 500, int $offset = 0): array
    {
        return $this->request('GET', "/contacts/lists/{$listId}/contacts?" . http_build_query([
            'limit'  => min(500, max(1, $limit)),
            'offset' => max(0, $offset),
        ]));
    }

    public function getContact(string $email): array
    {
        $email = trim($email);
        if ($email === '') {
            return [
                'ok'    => false,
                'error' => 'E-posta adresi boş olamaz.',
            ];
        }

        return $this->request('GET', '/contacts/' . rawurlencode($email));
    }

    // =========================================================================
    // TOPLU (BULK) SENKRONİZASYON (43 & 51 LİSTELERİ + BLACKLIST + MODIFY DATE)
    // =========================================================================

    /**
     * Toplu senkronizasyon (Bulk Sync):
     * 1) Brevo kişilerini toplu çeker (GET /contacts?limit=1000) ve e-posta ile indeksler.
     * 2) Lokal DB izin kayıtlarını tek sorguda çeker ve bellekte karşılaştırır.
     * 3) modifiedAt (Brevo) vs updated_at (Lokal) zaman damgasına göre karar verir:
     *    - Brevo daha güncelse -> Lokal DB + log tablosu güncellenir (pull_from_brevo).
     *    - Lokal daha güncelse:
     *        * Brevo'da yoksa -> toplu import (POST /contacts/import)
     *        * Brevo'da emailBlacklisted=true ve lokal izin verdiyse -> PUT /contacts/{email}
     *          (emailBlacklisted: false + listIds + unlinkListIds)
     *        * Diğer liste ekleme/çıkarma işlemleri -> 150'şerli toplu paketler:
     *            - POST /contacts/lists/43/contacts/add & /remove
     *            - POST /contacts/lists/51/contacts/add & /remove
     *
     * dryRun=true iken Brevo'ya HİÇBİR yazma isteği gitmez; plan ve gönderilecek istekler döner.
     *
     * @return array<string, mixed>
     */
    public function syncBulk(?string $modifiedSince = null): array
    {
        $brevoFetch = $this->getAllContacts($modifiedSince);
        if (!($brevoFetch['ok'] ?? false)) {
            return [
                'ok'    => false,
                'stage' => 'brevo_fetch',
                'error' => $brevoFetch,
            ];
        }

        $brevoByEmail = [];
        foreach ($brevoFetch['contacts'] as $contact) {
            $emailKey = strtolower(trim((string) ($contact['email'] ?? '')));
            if ($emailKey !== '') {
                $brevoByEmail[$emailKey] = $contact;
            }
        }

        $localRows = $this->getAllLocalPermissionRows();

        return $this->reconcileBulk($localRows, $brevoByEmail, count($brevoFetch['contacts']));
    }

    /**
     * Tek bir müşteri (e-posta) için hızlı test / senkronizasyon çalıştırır.
     */
    public function syncSingleEmail(string $email): array
    {
        return $this->syncEmails([$email]);
    }

    /**
     * Seçili bir veya birden fazla e-posta için senkronizasyon çalıştırır.
     * Tüm Brevo listesini çekmek yerine yalnızca verilen e-postaları sorgular
     * ve syncBulk() ile birebir aynı toplu istek + log + rapor çıktısını üretir.
     *
     * @param array<int, string> $emails
     * @return array<string, mixed>
     */
    public function syncEmails(array $emails): array
    {
        $cleanEmails = array_values(array_unique(array_filter(array_map(
            static fn ($e): string => trim((string) $e),
            $emails
        ))));

        if (empty($cleanEmails)) {
            return [
                'ok'    => false,
                'stage' => 'validation',
                'error' => 'En az bir e-posta adresi verilmelidir.',
            ];
        }

        $localRows    = [];
        $brevoByEmail = [];
        $missingLocal = [];

        foreach ($cleanEmails as $email) {
            $localRow = $this->getUserPermissionByEmail($email);
            if ($localRow === null) {
                $missingLocal[] = $email;
                continue;
            }
            $localRows[] = $localRow;

            $brevoRes = $this->getContact($email);
            if (($brevoRes['status'] ?? 0) === 404) {
                continue;
            }
            if (($brevoRes['ok'] ?? false) && is_array($brevoRes['data'] ?? null)) {
                $brevoByEmail[strtolower($email)] = $brevoRes['data'];
            } else {
                return [
                    'ok'    => false,
                    'stage' => 'brevo_fetch',
                    'email' => $email,
                    'error' => $brevoRes,
                ];
            }
        }

        if (empty($localRows)) {
            return [
                'ok'    => false,
                'stage' => 'local_fetch',
                'error' => "Lokal DB'de bu e-postalar için izin kaydı bulunamadı: " . implode(', ', $missingLocal),
            ];
        }

        $result = $this->reconcileBulk($localRows, $brevoByEmail, count($brevoByEmail));
        if (!empty($missingLocal)) {
            $result['missing_in_local_db'] = $missingLocal;
        }

        return $result;
    }

    /**
     * Projeksiyon (Simülasyon) + CSV Dışa Aktarım:
     * Lokal DB'deki TÜM kayıtları ve Brevo'daki TÜM kişileri karşılaştırır;
     * işlem çalıştırılsaydı ne olacağını hesaplayıp Excel uyumlu (UTF-8 BOM) CSV dosyasına yazar.
     *
     * GÜVENLİK: Bu fonksiyon çalışırken dryRun ve dryRunDb zorunlu olarak true yapılır;
     * Brevo'ya da lokal DB'ye de KESİNLİKLE yazmaz.
     *
     * @return array<string, mixed>
     */
    public function projectBulkToCsv(
        ?string $csvPath = null,
        ?string $modifiedSince = null,
        string $delimiter = ';',
        bool $onlyChanges = false
    ): array {
        $prevDryRun   = $this->dryRun;
        $prevDryRunDb = $this->dryRunDb;

        $this->dryRun   = true;
        $this->dryRunDb = true;

        try {
            $result = $this->syncBulk($modifiedSince);
        } finally {
            $this->dryRun   = $prevDryRun;
            $this->dryRunDb = $prevDryRunDb;
        }

        if (!($result['ok'] ?? false)) {
            return $result;
        }

        $targetPath = $csvPath ?? (__DIR__ . '/brevo_projection_' . date('Y-m-d_His') . '.csv');

        return $this->exportProjectionCsv($result, $targetPath, $delimiter, $onlyChanges);
    }

    /**
     * reconcileBulk() / syncBulk() sonucunu Excel uyumlu (UTF-8 BOM) CSV dosyasına aktarır.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public function exportProjectionCsv(
        array $result,
        string $csvPath,
        string $delimiter = ';',
        bool $onlyChanges = false
    ): array {
        if (!($result['ok'] ?? false)) {
            return $result;
        }

        $dir = dirname($csvPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return [
                'ok'    => false,
                'error' => "CSV klasörü oluşturulamadı: {$dir}",
            ];
        }

        $fp = @fopen($csvPath, 'wb');
        if ($fp === false) {
            return [
                'ok'    => false,
                'error' => "CSV dosyası yazılamadı: {$csvPath}",
            ];
        }

        // Excel'de Türkçe karakterlerin düzgün açılması için UTF-8 BOM
        fwrite($fp, "\xEF\xBB\xBF");

        $headers = [
            'user_id',
            'email',
            'durum',
            'yon',
            'kazanan',
            'lokal_updated_at',
            'brevo_modified_at',
            'lokal_kampanya_43',
            'lokal_bulten_51',
            'brevo_var_mi',
            'brevo_blacklist',
            'brevo_mevcut_listeler',
            'brevo_efektif_43',
            'brevo_efektif_51',
            'sonuc_kampanya_43',
            'sonuc_bulten_51',
            'sonuc_blacklist',
            'yapilacak_islem',
            'log_kaynagi',
            'sebep',
        ];
        fputcsv($fp, $headers, $delimiter, '"', '');

        $changesByUid = [];
        foreach (($result['changes'] ?? []) as $change) {
            $changesByUid[(int) $change['user_id']] = $change;
        }

        $statusLabels = [
            'in_sync'                   => 'DEGISIKLIK_YOK',
            'noop_not_in_brevo'         => 'BREVODA_YOK_IZINSIZ',
            'pull_from_brevo'           => 'BREVO_TO_LOKAL',
            'push_to_brevo_list_ops'    => 'LOKAL_TO_BREVO_LISTE',
            'push_to_brevo_unblacklist' => 'LOKAL_TO_BREVO_BLACKLIST',
            'push_to_brevo_create'      => 'LOKAL_TO_BREVO_YENI',
        ];

        $rowsWritten = 0;
        foreach (($result['details'] ?? []) as $d) {
            $uid    = (int) ($d['user_id'] ?? 0);
            $action = (string) ($d['action'] ?? '');
            $change = $changesByUid[$uid] ?? null;

            if ($onlyChanges && $change === null) {
                continue;
            }

            $brevoExists = $d['brevo_permissions'] !== null;
            $local43     = (int) ($d['local_permissions']['email_campaign'] ?? 0);
            $local51     = (int) ($d['local_permissions']['email_newsletter'] ?? 0);
            $brevo43     = $brevoExists ? (string) ((int) ($d['brevo_permissions']['email_campaign'] ?? 0)) : '-';
            $brevo51     = $brevoExists ? (string) ((int) ($d['brevo_permissions']['email_newsletter'] ?? 0)) : '-';
            $brevoBl     = $brevoExists ? (!empty($d['brevo_blacklisted']) ? '1' : '0') : '-';
            $brevoLists  = isset($d['brevo_list_ids']) && is_array($d['brevo_list_ids'])
                ? implode(',', $d['brevo_list_ids'])
                : ($brevoExists ? '' : '-');

            if ($change !== null) {
                $direction  = (string) ($change['direction'] ?? '-');
                $result43   = (string) ((int) ($change['after']['email_campaign'] ?? $local43));
                $result51   = (string) ((int) ($change['after']['email_newsletter'] ?? $local51));
                $resultBl   = !empty($change['after']['email_blacklisted']) ? '1' : '0';
                $opsText    = implode(' | ', $change['operations'] ?? []);
                $logSource  = (string) ($change['action_source'] ?? '-');
                $reasonText = (string) ($change['reason'] ?? '-');
            } else {
                $direction  = 'Eşit';
                $result43   = (string) $local43;
                $result51   = (string) $local51;
                $resultBl   = $brevoBl;
                $opsText    = $action === 'noop_not_in_brevo' ? "Brevo'da yok ve lokalde izinsiz (işlem yok)" : 'Değişiklik yok';
                $logSource  = '-';
                $reasonText = 'İzinler zaten eşit';
            }

            fputcsv($fp, [
                $uid,
                (string) ($d['email'] ?? ''),
                $statusLabels[$action] ?? strtoupper($action),
                $direction,
                (string) ($d['winner'] ?? 'none'),
                (string) ($d['local_updated_at'] ?? ''),
                (string) ($d['brevo_modified_at'] ?? ''),
                $local43,
                $local51,
                $brevoExists ? 'EVET' : 'HAYIR',
                $brevoBl,
                $brevoLists,
                $brevo43,
                $brevo51,
                $result43,
                $result51,
                $resultBl,
                $opsText,
                $logSource,
                $reasonText,
            ], $delimiter, '"', '');

            $rowsWritten++;
        }

        fclose($fp);

        $plan = $result['plan'] ?? [];
        $s    = $result['summary'] ?? [];

        return [
            'ok'            => true,
            'csv_path'      => $csvPath,
            'rows_written'  => $rowsWritten,
            'summary'       => $s,
            'requests_plan' => [
                'total_brevo_requests' => count($result['brevo_requests'] ?? []),
                'list_43_add_count'    => count($plan['list_43_add'] ?? []),
                'list_43_remove_count' => count($plan['list_43_remove'] ?? []),
                'list_51_add_count'    => count($plan['list_51_add'] ?? []),
                'list_51_remove_count' => count($plan['list_51_remove'] ?? []),
                'unblacklist_count'    => count($plan['unblacklist_and_update'] ?? []),
                'create_count'         => (int) ($s['push_to_brevo_create'] ?? 0),
                'pull_to_local_count'  => (int) ($s['pull_from_brevo'] ?? 0),
            ],
        ];
    }

    /**
     * Toplu karşılaştırma ve toplu istek çalıştırıcı (bellekteki verilerle doğrudan test edilebilir).
     *
     * @param array<int, array<string, mixed>>    $localRows
     * @param array<string, array<string, mixed>> $brevoByEmail Küçük harf e-posta anahtarlı Brevo contact haritası
     * @return array<string, mixed>
     */
    public function reconcileBulk(array $localRows, array $brevoByEmail, ?int $brevoTotalFetched = null): array
    {
        $listMap = $this->getActiveListMap();

        $listAddQueues    = [];
        $listRemoveQueues = [];
        foreach ($listMap as $listId) {
            $listAddQueues[$listId]    = [];
            $listRemoveQueues[$listId] = [];
        }

        $createQueues      = []; // '43,51' => ['listIds' => [43, 51], 'emails' => [...], 'user_ids' => [...], 'rows' => [...]]
        $unblacklistQueue  = []; // [['user_id' => ..., 'email' => ..., 'payload' => ..., 'row' => ...]]
        $listOpRows        = []; // user_id => $localRow
        $pullFromBrevoPlan = [];
        $inSyncUserIds     = [];
        $listOpUserIds     = [];
        $details           = [];
        $changes           = [];
        $changeIndexByUid  = [];

        $summary = [
            'brevo_contacts_fetched'    => $brevoTotalFetched ?? count($brevoByEmail),
            'local_users_checked'       => count($localRows),
            'in_sync'                   => 0,
            'pull_from_brevo'           => 0,
            'push_to_brevo_create'      => 0,
            'push_to_brevo_unblacklist' => 0,
            'push_to_brevo_list_ops'    => 0,
            'noop_not_in_brevo'         => 0,
            'logs_written'              => 0,
        ];

        foreach ($localRows as $localRow) {
            $userId   = (int) $localRow['user_id'];
            $email    = trim((string) $localRow['email']);
            $emailKey = strtolower($email);
            if ($emailKey === '') {
                continue;
            }

            $localPerms   = $this->extractPermissionsFromLocal($localRow);
            $localTs      = $this->parseTimestamp((string) ($localRow['updated_at'] ?? ''), $this->localTimezone);
            $brevoContact = $brevoByEmail[$emailKey] ?? null;

            // 1) Brevo'da yok
            if ($brevoContact === null) {
                $targetListIds = $this->getTargetListIdsForPermissions($localPerms);
                if (empty($targetListIds)) {
                    $summary['noop_not_in_brevo']++;
                    $inSyncUserIds[] = $userId;
                    $details[] = [
                        'user_id'           => $userId,
                        'email'             => $email,
                        'action'            => 'noop_not_in_brevo',
                        'winner'            => 'none',
                        'local_updated_at'  => $localRow['updated_at'] ?? null,
                        'brevo_modified_at' => null,
                        'local_permissions' => $localPerms,
                        'brevo_permissions' => null,
                    ];
                    continue;
                }

                sort($targetListIds);
                $groupKey = implode(',', $targetListIds);
                if (!isset($createQueues[$groupKey])) {
                    $createQueues[$groupKey] = [
                        'listIds'  => $targetListIds,
                        'emails'   => [],
                        'user_ids' => [],
                        'rows'     => [],
                    ];
                }
                $createQueues[$groupKey]['emails'][]   = $email;
                $createQueues[$groupKey]['user_ids'][] = $userId;
                $createQueues[$groupKey]['rows'][]     = $localRow;

                $ops = array_map(static fn (int $id): string => "Liste {$id}'e ekle (yeni kişi)", $targetListIds);
                $changeEntry = [
                    'user_id'       => $userId,
                    'email'         => $email,
                    'direction'     => 'Lokal -> Brevo',
                    'action'        => 'push_to_brevo_create',
                    'action_source' => 'local_to_brevo_create',
                    'reason'        => sprintf("Brevo'da kayıt yok, lokalde izinli (Lokal: %s)", $localRow['updated_at'] ?? '-'),
                    'before'        => [
                        'target'            => 'Brevo',
                        'exists'            => false,
                        'email_campaign'    => null,
                        'email_newsletter'  => null,
                        'email_blacklisted' => null,
                    ],
                    'after'         => [
                        'target'            => 'Brevo',
                        'exists'            => true,
                        'email_campaign'    => $localPerms['email_campaign'] ?? 0,
                        'email_newsletter'  => $localPerms['email_newsletter'] ?? 0,
                        'email_blacklisted' => false,
                    ],
                    'operations'    => $ops,
                    'logged'        => false,
                ];
                $changeEntry['message'] = $this->formatChangeLine($changeEntry);
                $changeIndexByUid[$userId] = count($changes);
                $changes[] = $changeEntry;

                $summary['push_to_brevo_create']++;
                $details[] = [
                    'user_id'           => $userId,
                    'email'             => $email,
                    'action'            => 'push_to_brevo_create',
                    'winner'            => 'local',
                    'local_updated_at'  => $localRow['updated_at'] ?? null,
                    'brevo_modified_at' => null,
                    'local_permissions' => $localPerms,
                    'brevo_permissions' => null,
                    'target_list_ids'   => $targetListIds,
                ];
                continue;
            }

            // 2) Brevo'da mevcut -> izin ve modify date karşılaştır
            $brevoPerms       = $this->extractPermissionsFromBrevo($brevoContact);
            $brevoModifiedAt  = (string) ($brevoContact['modifiedAt'] ?? $brevoContact['createdAt'] ?? '');
            $brevoTs          = $this->parseTimestamp($brevoModifiedAt);
            $emailBlacklisted = !empty($brevoContact['emailBlacklisted']);
            $currentListIds   = array_map('intval', $brevoContact['listIds'] ?? []);

            // İzinler aynı ve blacklist kaynaklı kalıntı liste temizliği gerekmiyorsa in_sync
            $hasStaleListMembership = false;
            foreach ($listMap as $col => $listId) {
                if (empty($localPerms[$col]) && in_array($listId, $currentListIds, true)) {
                    $hasStaleListMembership = true;
                    break;
                }
            }

            if ($localPerms === $brevoPerms && !$hasStaleListMembership) {
                $summary['in_sync']++;
                $inSyncUserIds[] = $userId;
                $details[] = [
                    'user_id'           => $userId,
                    'email'             => $email,
                    'action'            => 'in_sync',
                    'winner'            => 'none',
                    'local_updated_at'  => $localRow['updated_at'] ?? null,
                    'brevo_modified_at' => $brevoModifiedAt,
                    'brevo_blacklisted' => $emailBlacklisted,
                    'brevo_list_ids'    => $currentListIds,
                    'local_permissions' => $localPerms,
                    'brevo_permissions' => $brevoPerms,
                ];
                continue;
            }

            // 3) Fark var: Brevo daha güncelse -> Lokal DB'yi güncelle + log tablosuna yaz
            if ($localPerms !== $brevoPerms && $brevoTs !== null && ($localTs === null || $brevoTs > $localTs)) {
                $dbUpdated = false;
                if (!$this->dryRunDb) {
                    $dbUpdated = $this->applyBrevoPermissionsToLocal($localRow, $brevoPerms, $brevoTs);
                    if ($dbUpdated) {
                        $summary['logs_written']++;
                    }
                }

                $ops = [];
                foreach ($listMap as $col => $listId) {
                    $oldVal = $localPerms[$col] ?? 0;
                    $newVal = $brevoPerms[$col] ?? 0;
                    if ($oldVal !== $newVal) {
                        $ops[] = "{$col}: {$oldVal} -> {$newVal}";
                    }
                }
                if ($emailBlacklisted) {
                    $ops[] = 'Brevo emailBlacklisted=1 nedeniyle izinler kapatıldı';
                }

                $changeEntry = [
                    'user_id'       => $userId,
                    'email'         => $email,
                    'direction'     => 'Brevo -> Lokal',
                    'action'        => 'pull_from_brevo',
                    'action_source' => 'brevo_to_local',
                    'reason'        => sprintf(
                        'Brevo daha güncel (Brevo: %s > Lokal: %s)',
                        $this->formatForLocalDb($brevoTs),
                        $localRow['updated_at'] ?? '-'
                    ),
                    'before'        => [
                        'target'            => 'Lokal DB',
                        'email_campaign'    => $localPerms['email_campaign'] ?? 0,
                        'email_newsletter'  => $localPerms['email_newsletter'] ?? 0,
                        'email_blacklisted' => $emailBlacklisted,
                    ],
                    'after'         => [
                        'target'            => 'Lokal DB',
                        'email_campaign'    => $brevoPerms['email_campaign'] ?? 0,
                        'email_newsletter'  => $brevoPerms['email_newsletter'] ?? 0,
                        'email_blacklisted' => $emailBlacklisted,
                    ],
                    'operations'    => $ops,
                    'logged'        => $dbUpdated,
                ];
                $changeEntry['message'] = $this->formatChangeLine($changeEntry);
                $changes[] = $changeEntry;

                $summary['pull_from_brevo']++;
                $pullFromBrevoPlan[] = [
                    'user_id'           => $userId,
                    'email'             => $email,
                    'before'            => $localPerms,
                    'after'             => $brevoPerms,
                    'brevo_modified_at' => $brevoModifiedAt,
                    'db_updated'        => $dbUpdated,
                ];
                $details[] = [
                    'user_id'           => $userId,
                    'email'             => $email,
                    'action'            => 'pull_from_brevo',
                    'winner'            => 'brevo',
                    'local_updated_at'  => $localRow['updated_at'] ?? null,
                    'brevo_modified_at' => $brevoModifiedAt,
                    'brevo_blacklisted' => $emailBlacklisted,
                    'brevo_list_ids'    => $currentListIds,
                    'local_permissions' => $localPerms,
                    'brevo_permissions' => $brevoPerms,
                    'db_updated'        => $dbUpdated,
                ];
                continue;
            }

            // 4) Lokal daha güncel (veya eşit) -> Brevo listelerini (ve gerekirse blacklist'i) güncelle
            $hasAnyActiveLocal = in_array(1, $localPerms, true);
            $brevoDisplayDate  = $brevoTs !== null ? $this->formatForLocalDb($brevoTs) : $brevoModifiedAt;

            // Blacklist => 1 ise ve lokal izin veriyorsa blacklist'i kaldırıp listeleri tek PUT ile eşitle
            if ($emailBlacklisted && $hasAnyActiveLocal) {
                $payload = $this->buildUpdateContactPayload($localPerms, $brevoContact);
                $unblacklistQueue[] = [
                    'user_id' => $userId,
                    'email'   => $email,
                    'payload' => $payload,
                    'row'     => $localRow,
                ];

                $ops = ['Blacklist kaldır (emailBlacklisted: 1 -> 0)'];
                foreach (($payload['listIds'] ?? []) as $lid) {
                    $ops[] = "Liste {$lid}'e ekle";
                }
                foreach (($payload['unlinkListIds'] ?? []) as $lid) {
                    $ops[] = "Liste {$lid}'ten çıkar";
                }

                $changeEntry = [
                    'user_id'       => $userId,
                    'email'         => $email,
                    'direction'     => 'Lokal -> Brevo',
                    'action'        => 'push_to_brevo_unblacklist',
                    'action_source' => 'local_to_brevo_unblacklist',
                    'reason'        => sprintf(
                        'Lokal daha güncel (Lokal: %s >= Brevo: %s)',
                        $localRow['updated_at'] ?? '-',
                        $brevoDisplayDate
                    ),
                    'before'        => [
                        'target'            => 'Brevo',
                        'email_campaign'    => $brevoPerms['email_campaign'] ?? 0,
                        'email_newsletter'  => $brevoPerms['email_newsletter'] ?? 0,
                        'email_blacklisted' => true,
                        'brevo_list_ids'    => $currentListIds,
                    ],
                    'after'         => [
                        'target'            => 'Brevo',
                        'email_campaign'    => $localPerms['email_campaign'] ?? 0,
                        'email_newsletter'  => $localPerms['email_newsletter'] ?? 0,
                        'email_blacklisted' => false,
                    ],
                    'operations'    => $ops,
                    'logged'        => false,
                ];
                $changeEntry['message'] = $this->formatChangeLine($changeEntry);
                $changeIndexByUid[$userId] = count($changes);
                $changes[] = $changeEntry;

                $summary['push_to_brevo_unblacklist']++;
                $details[] = [
                    'user_id'           => $userId,
                    'email'             => $email,
                    'action'            => 'push_to_brevo_unblacklist',
                    'winner'            => 'local',
                    'local_updated_at'  => $localRow['updated_at'] ?? null,
                    'brevo_modified_at' => $brevoModifiedAt,
                    'brevo_blacklisted' => true,
                    'brevo_list_ids'    => $currentListIds,
                    'local_permissions' => $localPerms,
                    'brevo_permissions' => $brevoPerms,
                    'payload'           => $payload,
                ];
                continue;
            }

            // Normal liste ekleme / çıkarma kuyruklarına ekle (43 ve 51)
            $userListActions = [];
            $ops             = [];
            foreach ($listMap as $col => $listId) {
                $wantActive = !empty($localPerms[$col]);
                $isInList   = in_array($listId, $currentListIds, true);

                if ($wantActive && !$isInList) {
                    $listAddQueues[$listId][] = $email;
                    $userListActions[] = "add_list_{$listId}";
                    $ops[] = "Liste {$listId}'e ekle ({$col}=1)";
                } elseif (!$wantActive && $isInList) {
                    $listRemoveQueues[$listId][] = $email;
                    $userListActions[] = "remove_list_{$listId}";
                    $ops[] = "Liste {$listId}'ten çıkar ({$col}=0)";
                }
            }

            if (empty($userListActions)) {
                $summary['in_sync']++;
                $inSyncUserIds[] = $userId;
                continue;
            }

            $listOpUserIds[]     = $userId;
            $listOpRows[$userId] = $localRow;

            $changeEntry = [
                'user_id'       => $userId,
                'email'         => $email,
                'direction'     => 'Lokal -> Brevo',
                'action'        => 'push_to_brevo_list_ops',
                'action_source' => 'local_to_brevo_list',
                'reason'        => sprintf(
                    'Lokal daha güncel (Lokal: %s >= Brevo: %s)',
                    $localRow['updated_at'] ?? '-',
                    $brevoDisplayDate
                ),
                'before'        => [
                    'target'            => 'Brevo',
                    'email_campaign'    => $brevoPerms['email_campaign'] ?? 0,
                    'email_newsletter'  => $brevoPerms['email_newsletter'] ?? 0,
                    'email_blacklisted' => $emailBlacklisted,
                    'brevo_list_ids'    => $currentListIds,
                ],
                'after'         => [
                    'target'            => 'Brevo',
                    'email_campaign'    => $localPerms['email_campaign'] ?? 0,
                    'email_newsletter'  => $localPerms['email_newsletter'] ?? 0,
                    'email_blacklisted' => $emailBlacklisted,
                ],
                'operations'    => $ops,
                'logged'        => false,
            ];
            $changeEntry['message'] = $this->formatChangeLine($changeEntry);
            $changeIndexByUid[$userId] = count($changes);
            $changes[] = $changeEntry;

            $summary['push_to_brevo_list_ops']++;
            $details[] = [
                'user_id'           => $userId,
                'email'             => $email,
                'action'            => 'push_to_brevo_list_ops',
                'winner'            => 'local',
                'local_updated_at'  => $localRow['updated_at'] ?? null,
                'brevo_modified_at' => $brevoModifiedAt,
                'brevo_blacklisted' => $emailBlacklisted,
                'brevo_list_ids'    => $currentListIds,
                'local_permissions' => $localPerms,
                'brevo_permissions' => $brevoPerms,
                'list_actions'      => $userListActions,
            ];
        }

        // --- Toplu Brevo İsteklerini Çalıştır (dryRun=true iken bloklanır ve önizleme döner) ---
        $brevoRequests = [];
        $syncedUserIds = $inSyncUserIds;
        $listOpsAllOk  = true;

        // A) Yeni kişiler (POST /contacts/import veya tekil POST /contacts)
        foreach ($createQueues as $group) {
            if (count($group['emails']) === 1) {
                $res = $this->request('POST', '/contacts', [
                    'email'            => $group['emails'][0],
                    'listIds'          => $group['listIds'],
                    'emailBlacklisted' => false,
                    'updateEnabled'    => true,
                ]);
            } else {
                $res = $this->importContacts($group['emails'], $group['listIds']);
            }
            $brevoRequests[] = $res;

            if (($res['ok'] ?? false) === true && empty($res['dry_run'])) {
                array_push($syncedUserIds, ...$group['user_ids']);
                if (!$this->dryRunDb) {
                    foreach ($group['rows'] as $row) {
                        $this->insertPermissionLog($row, 'local_to_brevo_create');
                        $summary['logs_written']++;
                        $uid = (int) $row['user_id'];
                        if (isset($changeIndexByUid[$uid])) {
                            $changes[$changeIndexByUid[$uid]]['logged'] = true;
                        }
                    }
                }
            }
        }

        // B) Blacklist kaldırma + liste eşitleme (PUT /contacts/{email})
        foreach ($unblacklistQueue as $item) {
            $res = $this->request('PUT', '/contacts/' . rawurlencode($item['email']), $item['payload']);
            $brevoRequests[] = $res;

            if (($res['ok'] ?? false) === true && empty($res['dry_run'])) {
                $syncedUserIds[] = $item['user_id'];
                if (!$this->dryRunDb) {
                    $this->insertPermissionLog($item['row'], 'local_to_brevo_unblacklist');
                    $summary['logs_written']++;
                    $uid = (int) $item['user_id'];
                    if (isset($changeIndexByUid[$uid])) {
                        $changes[$changeIndexByUid[$uid]]['logged'] = true;
                    }
                }
            }
        }

        // C) Toplu liste ekleme (150'şerli paketler: POST /contacts/lists/{listId}/contacts/add)
        foreach ($listAddQueues as $listId => $emails) {
            foreach (array_chunk(array_values(array_unique($emails)), 150) as $chunk) {
                $res = $this->addContactsToList((int) $listId, $chunk);
                $brevoRequests[] = $res;
                if (!($res['ok'] ?? false) || !empty($res['dry_run'])) {
                    $listOpsAllOk = false;
                }
            }
        }

        // D) Toplu liste çıkarma (150'şerli paketler: POST /contacts/lists/{listId}/contacts/remove)
        foreach ($listRemoveQueues as $listId => $emails) {
            foreach (array_chunk(array_values(array_unique($emails)), 150) as $chunk) {
                $res = $this->removeContactsFromList((int) $listId, $chunk);
                $brevoRequests[] = $res;
                if (!($res['ok'] ?? false) || !empty($res['dry_run'])) {
                    $listOpsAllOk = false;
                }
            }
        }

        if ($listOpsAllOk && !$this->dryRun && !empty($listOpUserIds)) {
            array_push($syncedUserIds, ...$listOpUserIds);
            if (!$this->dryRunDb) {
                foreach ($listOpRows as $uid => $row) {
                    $this->insertPermissionLog($row, 'local_to_brevo_list');
                    $summary['logs_written']++;
                    if (isset($changeIndexByUid[$uid])) {
                        $changes[$changeIndexByUid[$uid]]['logged'] = true;
                    }
                }
            }
        }

        if (!$this->dryRunDb && !empty($syncedUserIds)) {
            $this->markAsSyncedBatch($syncedUserIds);
        }

        $plan = [];
        foreach ($listMap as $col => $listId) {
            $plan["list_{$listId}_add"]    = array_values(array_unique($listAddQueues[$listId]));
            $plan["list_{$listId}_remove"] = array_values(array_unique($listRemoveQueues[$listId]));
        }
        $plan['unblacklist_and_update'] = array_map(
            static fn (array $item): array => [
                'user_id' => $item['user_id'],
                'email'   => $item['email'],
                'payload' => $item['payload'],
            ],
            $unblacklistQueue
        );
        $plan['create_in_brevo'] = array_map(
            static fn (array $g): array => [
                'listIds'  => $g['listIds'],
                'emails'   => $g['emails'],
                'user_ids' => $g['user_ids'],
            ],
            array_values($createQueues)
        );
        $plan['pull_from_brevo'] = $pullFromBrevoPlan;

        return [
            'ok'             => true,
            'dry_run_brevo'  => $this->dryRun,
            'dry_run_db'     => $this->dryRunDb,
            'summary'        => $summary,
            'changes'        => $changes,
            'plan'           => $plan,
            'brevo_requests' => $brevoRequests,
            'details'        => $details,
        ];
    }

    /**
     * syncBulk() sonucunu "önceki durum -> yeni durum" şeklinde okunaklı metin raporuna çevirir.
     *
     * @param array<string, mixed> $result
     */
    public function renderReport(array $result): string
    {
        if (!($result['ok'] ?? false)) {
            return "HATA:\n" . json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        }

        $s       = $result['summary'] ?? [];
        $changes = $result['changes'] ?? [];
        $reqs    = $result['brevo_requests'] ?? [];

        $lines = [
            '=== BREVO TOPLU SENKRONİZASYON RAPORU ===',
            sprintf(
                'Mod: Brevo %s | Whitelist: %s | Lokal DB %s',
                !empty($result['dry_run_brevo']) ? 'DRY-RUN (Kapalı)' : 'CANLI (Aktif)',
                empty($this->allowedWriteEmails) ? 'YOK (Tümü açık)' : implode(', ', $this->allowedWriteEmails),
                !empty($result['dry_run_db']) ? 'DRY-RUN (DB yazma kapalı)' : 'AKTİF'
            ),
            sprintf(
                'Özet: Brevo=%d kişi | Lokal=%d kişi | Eşit=%d | Brevo->Lokal=%d | Lokal->Brevo(Yeni=%d, Blacklist=%d, Liste=%d) | Log=%d',
                (int) ($s['brevo_contacts_fetched'] ?? 0),
                (int) ($s['local_users_checked'] ?? 0),
                (int) ($s['in_sync'] ?? 0),
                (int) ($s['pull_from_brevo'] ?? 0),
                (int) ($s['push_to_brevo_create'] ?? 0),
                (int) ($s['push_to_brevo_unblacklist'] ?? 0),
                (int) ($s['push_to_brevo_list_ops'] ?? 0),
                (int) ($s['logs_written'] ?? 0)
            ),
            '',
        ];

        if (empty($changes)) {
            $lines[] = 'Değişiklik yok, tüm kayıtlar senkron durumda.';
            $details = $result['details'] ?? [];
            if (!empty($details) && count($details) <= 5) {
                $lines[] = '';
                $lines[] = '--- MEVCUT DURUM ---';
                foreach ($details as $d) {
                    $lines[] = sprintf(
                        '[#%d %s] (%s) Lokal(%s): Kampanya(43)=%d, Bülten(51)=%d | Brevo(%s): Kampanya(43)=%s, Bülten(51)=%s, Blacklist=%d',
                        (int) ($d['user_id'] ?? 0),
                        $d['email'] ?? '-',
                        $d['action'] ?? '-',
                        $d['local_updated_at'] ?? '-',
                        (int) ($d['local_permissions']['email_campaign'] ?? 0),
                        (int) ($d['local_permissions']['email_newsletter'] ?? 0),
                        $d['brevo_modified_at'] ?? '-',
                        isset($d['brevo_permissions']['email_campaign']) ? (string) $d['brevo_permissions']['email_campaign'] : '-',
                        isset($d['brevo_permissions']['email_newsletter']) ? (string) $d['brevo_permissions']['email_newsletter'] : '-',
                        !empty($d['brevo_blacklisted']) ? 1 : 0
                    );
                }
            }
        } else {
            $lines[] = '--- DEĞİŞİKLİKLER (' . count($changes) . ') ---';
            foreach ($changes as $i => $change) {
                $logTag = !empty($change['logged'])
                    ? '[LOGLANDI: ' . $change['action_source'] . ']'
                    : ($change['direction'] === 'Lokal -> Brevo' && !empty($result['dry_run_brevo'])
                        ? '[DRY-RUN: canlıda loglanacak (' . $change['action_source'] . ')]'
                        : '[LOGLANMADI]');

                $lines[] = sprintf('%d) %s %s', $i + 1, $change['message'], $logTag);
            }
        }

        if (!empty($reqs)) {
            $lines[] = '';
            $lines[] = '--- BREVO İSTEKLERİ (' . count($reqs) . ') ---';
            foreach ($reqs as $i => $req) {
                $statusTag = !empty($req['dry_run']) ? 'DRY-RUN BLOKLANDI' : ('HTTP ' . ($req['status'] ?? '-'));
                $lines[] = sprintf(
                    '%d) [%s] %s %s => %s',
                    $i + 1,
                    $statusTag,
                    $req['method'] ?? 'POST',
                    $req['url'] ?? '',
                    json_encode($req['payload'] ?? $req['data'] ?? [], JSON_UNESCAPED_UNICODE)
                );
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Bir Brevo kişisinin emailBlacklisted durumunu günceller (whitelist korumalı).
     *
     * @return array<string, mixed>
     */
    public function setEmailBlacklisted(string $email, bool $blacklisted): array
    {
        return $this->request('PUT', '/contacts/' . rawurlencode(trim($email)), [
            'emailBlacklisted' => $blacklisted,
        ]);
    }

    /**
     * Bir Brevo listesine toplu kişi ekler (maks. 150 e-posta / istek).
     *
     * @param array<int, string> $emails
     * @return array<string, mixed>
     */
    public function addContactsToList(int $listId, array $emails): array
    {
        return $this->request('POST', "/contacts/lists/{$listId}/contacts/add", [
            'emails' => array_values($emails),
        ]);
    }

    /**
     * Bir Brevo listesinden toplu kişi çıkarır (maks. 150 e-posta / istek).
     *
     * @param array<int, string> $emails
     * @return array<string, mixed>
     */
    public function removeContactsFromList(int $listId, array $emails): array
    {
        return $this->request('POST', "/contacts/lists/{$listId}/contacts/remove", [
            'emails' => array_values($emails),
        ]);
    }

    /**
     * Brevo'da henüz bulunmayan kişileri toplu olarak oluşturup listelere ekler.
     *
     * @param array<int, string> $emails
     * @param array<int, int>    $listIds
     * @return array<string, mixed>
     */
    public function importContacts(array $emails, array $listIds): array
    {
        $jsonBody = [];
        foreach ($emails as $email) {
            $jsonBody[] = ['email' => $email];
        }

        return $this->request('POST', '/contacts/import', [
            'jsonBody'               => $jsonBody,
            'listIds'                => array_values($listIds),
            'emailBlacklist'         => false,
            'updateExistingContacts' => true,
        ]);
    }

    // =========================================================================
    // CRON & ÇİFT YÖNLÜ ZAMAN DAMGASI SENKRONİZASYONU
    // =========================================================================

    /**
     * Cron'un çağıracağı ana metod:
     * 1) Brevo'da son senkrondan beri değişen kayıtları çeker ve lokal DB ile karşılaştırır.
     * 2) Lokal DB'de bekleyen (brevo_sync_date IS NULL veya updated_at > brevo_sync_date) kayıtları
     *    Brevo ile karşılaştırır.
     *
     * @return array<string, mixed>
     */
    public function runCronSync(?string $modifiedSince = null, int $localLimit = 50, int $brevoLimit = 1000): array
    {
        $brevoSide = $this->syncBrevoModified($modifiedSince, $brevoLimit);
        $localSide = $this->syncLocalPending($localLimit);

        return [
            'dry_run_brevo'  => $this->dryRun,
            'dry_run_db'     => $this->dryRunDb,
            'brevo_modified' => $brevoSide,
            'local_pending'  => $localSide,
        ];
    }

    /**
     * Brevo tarafında $modifiedSince sonrasında güncellenen kişileri çeker
     * ve lokal DB'de karşılığı varsa zaman damgasına göre eşitler.
     *
     * @return array<string, mixed>
     */
    public function syncBrevoModified(?string $modifiedSince = null, int $limit = 1000, int $maxPages = 50): array
    {
        $sinceIso = $modifiedSince !== null
            ? $this->normalizeModifiedSince($modifiedSince)
            : $this->resolveDefaultModifiedSince();

        $limit   = min(1000, max(1, $limit));
        $results = [];
        $offset  = 0;

        for ($page = 0; $page < $maxPages; $page++) {
            $res = $this->getContacts($limit, $offset, $sinceIso);
            if (!($res['ok'] ?? false)) {
                return [
                    'ok'             => false,
                    'modified_since' => $sinceIso,
                    'error'          => $res,
                    'processed'      => $results,
                ];
            }

            $contacts = $res['data']['contacts'] ?? [];
            if (empty($contacts)) {
                break;
            }

            foreach ($contacts as $contact) {
                $email = (string) ($contact['email'] ?? '');
                if ($email === '') {
                    continue;
                }

                $localRow = $this->getUserPermissionByEmail($email);
                if ($localRow === null) {
                    $results[] = [
                        'email'  => $email,
                        'action' => 'skipped_not_in_local_db',
                    ];
                    continue;
                }

                $results[] = $this->reconcileUser($localRow, $contact);
            }

            if (count($contacts) < $limit) {
                break;
            }
            $offset += $limit;
        }

        return [
            'ok'             => true,
            'modified_since' => $sinceIso,
            'count'          => count($results),
            'processed'      => $results,
        ];
    }

    /**
     * Lokal DB'de henüz senkronlanmamış veya updated_at > brevo_sync_date olan kayıtları
     * Brevo ile karşılaştırıp senkronize eder.
     *
     * @return array<string, mixed>
     */
    public function syncLocalPending(int $limit = 50): array
    {
        $rows = $this->getPendingSyncUsers($limit);
        $results = [];

        foreach ($rows as $localRow) {
            $results[] = $this->fetchAndReconcile($localRow);
        }

        return [
            'ok'        => true,
            'count'     => count($results),
            'processed' => $results,
        ];
    }

    /**
     * Tek bir kullanıcıyı user_id üzerinden Brevo ile karşılaştırır.
     *
     * @return array<string, mixed>
     */
    public function syncUser(int $userId): array
    {
        $localRow = $this->getUserPermission($userId);
        if ($localRow === null) {
            return [
                'ok'      => false,
                'message' => "Lokal kullanıcı veya izin kaydı bulunamadı (user_id={$userId}).",
            ];
        }

        return $this->fetchAndReconcile($localRow);
    }

    /**
     * Tek bir kullanıcıyı e-posta üzerinden Brevo ile karşılaştırır.
     *
     * @return array<string, mixed>
     */
    public function syncByEmail(string $email): array
    {
        $localRow = $this->getUserPermissionByEmail($email);
        if ($localRow === null) {
            return [
                'ok'      => false,
                'message' => "Lokal DB'de bu e-posta ile izin kaydı bulunamadı ({$email}).",
            ];
        }

        return $this->fetchAndReconcile($localRow);
    }

    /**
     * Brevo contact objesinden haritalı kolonların (43, 51) 0/1 izin durumunu çıkarır.
     *
     * @param array<string, mixed> $contact
     * @return array<string, int>
     */
    public function extractPermissionsFromBrevo(array $contact): array
    {
        $emailBlacklisted = !empty($contact['emailBlacklisted']);
        $listIds          = array_map('intval', $contact['listIds'] ?? []);
        $unsubscribedIds  = array_map('intval', $contact['listUnsubscribed'] ?? []);

        $permissions = [];
        foreach ($this->getActiveListMap() as $column => $listId) {
            $inList = in_array($listId, $listIds, true) && !in_array($listId, $unsubscribedIds, true);
            $permissions[$column] = (!$emailBlacklisted && $inList) ? 1 : 0;
        }

        return $permissions;
    }

    /**
     * Lokal kayıt ve Brevo contact bilgisini karşılaştırıp kazanan tarafa göre aksiyon alır.
     *
     * @param array<string, mixed>      $localRow
     * @param array<string, mixed>|null $brevoContact Brevo'da yoksa null (404)
     * @return array<string, mixed>
     */
    public function reconcileUser(array $localRow, ?array $brevoContact): array
    {
        $userId = (int) $localRow['user_id'];
        $email  = (string) $localRow['email'];

        $localPerms = $this->extractPermissionsFromLocal($localRow);
        $localTs    = $this->parseTimestamp((string) ($localRow['updated_at'] ?? ''), $this->localTimezone);

        // 1) Kullanıcı Brevo'da henüz yok (404)
        if ($brevoContact === null) {
            $activeListIds = $this->getTargetListIdsForPermissions($localPerms);

            if (empty($activeListIds)) {
                if (!$this->dryRunDb) {
                    $this->markAsSynced($userId);
                }

                return [
                    'user_id'           => $userId,
                    'email'             => $email,
                    'action'            => 'noop_not_in_brevo',
                    'winner'            => 'none',
                    'local_permissions' => $localPerms,
                    'brevo_permissions' => null,
                ];
            }

            $payload = [
                'email'         => $email,
                'listIds'       => $activeListIds,
                'updateEnabled' => true,
            ];
            $brevoRes = $this->request('POST', '/contacts', $payload);

            if (($brevoRes['ok'] ?? false) === true && empty($brevoRes['dry_run']) && !$this->dryRunDb) {
                $this->markAsSynced($userId);
                $this->insertPermissionLog($localRow, 'local_to_brevo_create');
            }

            return [
                'user_id'           => $userId,
                'email'             => $email,
                'action'            => 'push_to_brevo_create',
                'winner'            => 'local',
                'local_updated_at'  => $localRow['updated_at'] ?? null,
                'brevo_modified_at' => null,
                'local_permissions' => $localPerms,
                'brevo_permissions' => null,
                'brevo_response'    => $brevoRes,
            ];
        }

        // 2) Kullanıcı Brevo'da mevcut -> izinleri karşılaştır
        $brevoPerms      = $this->extractPermissionsFromBrevo($brevoContact);
        $brevoModifiedAt = (string) ($brevoContact['modifiedAt'] ?? $brevoContact['createdAt'] ?? '');
        $brevoTs         = $this->parseTimestamp($brevoModifiedAt);

        if ($localPerms === $brevoPerms) {
            if (!$this->dryRunDb) {
                $this->markAsSynced($userId);
            }

            return [
                'user_id'           => $userId,
                'email'             => $email,
                'action'            => 'in_sync',
                'winner'            => 'none',
                'local_updated_at'  => $localRow['updated_at'] ?? null,
                'brevo_modified_at' => $brevoModifiedAt,
                'local_permissions' => $localPerms,
                'brevo_permissions' => $brevoPerms,
            ];
        }

        // 3) Fark var -> Zaman damgası karşılaştırması (son güncelleyen kazanır)
        if ($brevoTs !== null && ($localTs === null || $brevoTs > $localTs)) {
            $dbUpdated = false;
            if (!$this->dryRunDb) {
                $dbUpdated = $this->applyBrevoPermissionsToLocal($localRow, $brevoPerms, $brevoTs);
            }

            return [
                'user_id'           => $userId,
                'email'             => $email,
                'action'            => 'pull_from_brevo',
                'winner'            => 'brevo',
                'local_updated_at'  => $localRow['updated_at'] ?? null,
                'brevo_modified_at' => $brevoModifiedAt,
                'local_ts'          => $localTs,
                'brevo_ts'          => $brevoTs,
                'local_permissions' => $localPerms,
                'brevo_permissions' => $brevoPerms,
                'db_updated'        => $dbUpdated,
                'dry_run_db'        => $this->dryRunDb,
            ];
        }

        // 4) Lokal daha güncel (veya eşit) -> Brevo'yu PUT /contacts/{email} ile güncelle
        $payload  = $this->buildUpdateContactPayload($localPerms, $brevoContact);
        $brevoRes = $this->request('PUT', '/contacts/' . rawurlencode($email), $payload);

        if (($brevoRes['ok'] ?? false) === true && empty($brevoRes['dry_run']) && !$this->dryRunDb) {
            $this->markAsSynced($userId);
            $this->insertPermissionLog($localRow, 'local_to_brevo_update');
        }

        return [
            'user_id'           => $userId,
            'email'             => $email,
            'action'            => 'push_to_brevo_update',
            'winner'            => 'local',
            'local_updated_at'  => $localRow['updated_at'] ?? null,
            'brevo_modified_at' => $brevoModifiedAt,
            'local_ts'          => $localTs,
            'brevo_ts'          => $brevoTs,
            'local_permissions' => $localPerms,
            'brevo_permissions' => $brevoPerms,
            'brevo_response'    => $brevoRes,
        ];
    }

    // =========================================================================
    // VERİTABANI İŞLEMLERİ
    // =========================================================================

    /**
     * Lokal DB'deki tüm kullanıcıları izinleriyle birlikte döner.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllLocalUsers(int $limit = 1000, int $offset = 0): array
    {
        $pdo = $this->requirePdo();
        $sql = sprintf(
            'SELECT u.%s AS user_id, u.%s AS email,
                    p.email_campaign, p.email_newsletter, p.gsm_campaign_sms, p.gsm_campaign_call,
                    p.reminder_date, p.decline_count, p.brevo_sync_date, p.updated_at
             FROM %s u
             LEFT JOIN %s p ON p.user_id = u.%s
             ORDER BY u.%s ASC
             LIMIT :limit OFFSET :offset',
            $this->tables['user_id_col'],
            $this->tables['user_email_col'],
            $this->tables['users'],
            $this->tables['permissions'],
            $this->tables['user_id_col'],
            $this->tables['user_id_col']
        );

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getUserPermission(int $userId): ?array
    {
        $pdo = $this->requirePdo();
        $sql = sprintf(
            'SELECT u.%s AS user_id, u.%s AS email,
                    p.email_campaign, p.email_newsletter, p.gsm_campaign_sms, p.gsm_campaign_call,
                    p.reminder_date, p.decline_count, p.brevo_sync_date, p.updated_at
             FROM %s p
             INNER JOIN %s u ON u.%s = p.user_id
             WHERE p.user_id = :user_id
             LIMIT 1',
            $this->tables['user_id_col'],
            $this->tables['user_email_col'],
            $this->tables['permissions'],
            $this->tables['users'],
            $this->tables['user_id_col']
        );

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public function getUserPermissionByEmail(string $email): ?array
    {
        $pdo = $this->requirePdo();
        $sql = sprintf(
            'SELECT u.%s AS user_id, u.%s AS email,
                    p.email_campaign, p.email_newsletter, p.gsm_campaign_sms, p.gsm_campaign_call,
                    p.reminder_date, p.decline_count, p.brevo_sync_date, p.updated_at
             FROM %s p
             INNER JOIN %s u ON u.%s = p.user_id
             WHERE u.%s = :email
             LIMIT 1',
            $this->tables['user_id_col'],
            $this->tables['user_email_col'],
            $this->tables['permissions'],
            $this->tables['users'],
            $this->tables['user_id_col'],
            $this->tables['user_email_col']
        );

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':email' => trim($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Henüz Brevo'ya aktarılmamış veya son aktarımdan sonra değişmiş kayıtları döner.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPendingSyncUsers(int $limit = 100): array
    {
        $pdo = $this->requirePdo();
        $sql = sprintf(
            'SELECT u.%s AS user_id, u.%s AS email,
                    p.email_campaign, p.email_newsletter, p.gsm_campaign_sms, p.gsm_campaign_call,
                    p.reminder_date, p.decline_count, p.brevo_sync_date, p.updated_at
             FROM %s p
             INNER JOIN %s u ON u.%s = p.user_id
             WHERE p.brevo_sync_date IS NULL OR p.updated_at > p.brevo_sync_date
             ORDER BY p.updated_at ASC
             LIMIT :limit',
            $this->tables['user_id_col'],
            $this->tables['user_email_col'],
            $this->tables['permissions'],
            $this->tables['users'],
            $this->tables['user_id_col']
        );

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Lokal veritabanında izinleri günceller ve log tablosuna kayıt atar.
     *
     * @param array<string, mixed> $permissions
     */
    public function saveUserPermission(
        int $userId,
        array $permissions,
        string $actionSource = 'editPage',
        ?string $ip = null
    ): bool {
        $pdo = $this->requirePdo();

        $data = [
            ':user_id'           => $userId,
            ':email_campaign'    => (int) !empty($permissions['email_campaign']),
            ':email_newsletter'  => (int) !empty($permissions['email_newsletter']),
            ':gsm_campaign_sms'  => (int) !empty($permissions['gsm_campaign_sms']),
            ':gsm_campaign_call' => (int) !empty($permissions['gsm_campaign_call']),
            ':reminder_date'     => $permissions['reminder_date'] ?? null,
            ':decline_count'     => (int) ($permissions['decline_count'] ?? 0),
        ];

        $pdo->beginTransaction();
        try {
            $upsertSql = sprintf(
                'INSERT INTO %s
                    (user_id, email_campaign, email_newsletter, gsm_campaign_sms, gsm_campaign_call, reminder_date, decline_count)
                 VALUES
                    (:user_id, :email_campaign, :email_newsletter, :gsm_campaign_sms, :gsm_campaign_call, :reminder_date, :decline_count)
                 ON DUPLICATE KEY UPDATE
                    email_campaign    = VALUES(email_campaign),
                    email_newsletter  = VALUES(email_newsletter),
                    gsm_campaign_sms  = VALUES(gsm_campaign_sms),
                    gsm_campaign_call = VALUES(gsm_campaign_call),
                    reminder_date     = VALUES(reminder_date),
                    decline_count     = VALUES(decline_count)',
                $this->tables['permissions']
            );
            $pdo->prepare($upsertSql)->execute($data);

            $logSql = sprintf(
                'INSERT INTO %s
                    (user_id, email_campaign, email_newsletter, gsm_campaign_sms, gsm_campaign_call, reminder_date, decline_count, action_source, ip)
                 VALUES
                    (:user_id, :email_campaign, :email_newsletter, :gsm_campaign_sms, :gsm_campaign_call, :reminder_date, :decline_count, :action_source, :ip)',
                $this->tables['permissions_log']
            );
            $pdo->prepare($logSql)->execute($data + [
                ':action_source' => $actionSource,
                ':ip'            => $ip ?? ($_SERVER['REMOTE_ADDR'] ?? null),
            ]);

            $pdo->commit();
            return true;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * İzin kaydı bulunan tüm lokal kullanıcıları tek sorguda döner (toplu senkronizasyon için).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllLocalPermissionRows(): array
    {
        $pdo = $this->requirePdo();
        $sql = sprintf(
            'SELECT u.%s AS user_id, u.%s AS email,
                    p.email_campaign, p.email_newsletter, p.gsm_campaign_sms, p.gsm_campaign_call,
                    p.reminder_date, p.decline_count, p.brevo_sync_date, p.updated_at
             FROM %s p
             INNER JOIN %s u ON u.%s = p.user_id
             ORDER BY u.%s ASC',
            $this->tables['user_id_col'],
            $this->tables['user_email_col'],
            $this->tables['permissions'],
            $this->tables['users'],
            $this->tables['user_id_col'],
            $this->tables['user_id_col']
        );

        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * updated_at kolonunu değiştirmeden birden fazla kullanıcının brevo_sync_date kolonunu günceller.
     *
     * @param array<int, int> $userIds
     */
    public function markAsSyncedBatch(array $userIds): int
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));
        if (empty($ids)) {
            return 0;
        }

        $pdo = $this->requirePdo();
        $updated = 0;

        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $sql = sprintf(
                'UPDATE %s SET brevo_sync_date = NOW(), updated_at = updated_at WHERE user_id IN (%s)',
                $this->tables['permissions'],
                $placeholders
            );
            $stmt = $pdo->prepare($sql);
            $stmt->execute($chunk);
            $updated += $stmt->rowCount();
        }

        return $updated;
    }

    /**
     * updated_at kolonunu değiştirmeden yalnızca brevo_sync_date'i günceller.
     */
    public function markAsSynced(int $userId): bool
    {
        $pdo = $this->requirePdo();
        $sql = sprintf(
            'UPDATE %s SET brevo_sync_date = NOW(), updated_at = updated_at WHERE user_id = :user_id',
            $this->tables['permissions']
        );

        return $pdo->prepare($sql)->execute([':user_id' => $userId]);
    }

    // =========================================================================
    // INTERNAL SYNC, HTTP & DB HELPERS
    // =========================================================================

    /**
     * @param array<string, mixed> $localRow
     * @return array<string, mixed>
     */
    private function fetchAndReconcile(array $localRow): array
    {
        $email = (string) $localRow['email'];
        $res   = $this->getContact($email);

        if (($res['status'] ?? 0) === 404) {
            return $this->reconcileUser($localRow, null);
        }

        if (!($res['ok'] ?? false) || !is_array($res['data'] ?? null)) {
            return [
                'ok'      => false,
                'user_id' => (int) $localRow['user_id'],
                'email'   => $email,
                'action'  => 'brevo_fetch_error',
                'error'   => $res,
            ];
        }

        return $this->reconcileUser($localRow, $res['data']);
    }

    /**
     * @param array<string, mixed> $localRow
     * @param array<string, int>   $brevoPerms
     */
    private function applyBrevoPermissionsToLocal(array $localRow, array $brevoPerms, int $brevoTs): bool
    {
        $pdo = $this->requirePdo();

        $userId          = (int) $localRow['user_id'];
        $emailCampaign   = $brevoPerms['email_campaign'] ?? (int) $localRow['email_campaign'];
        $emailNewsletter = $brevoPerms['email_newsletter'] ?? (int) $localRow['email_newsletter'];
        $gsmSms          = (int) $localRow['gsm_campaign_sms'];
        $gsmCall         = (int) $localRow['gsm_campaign_call'];
        $reminderDate    = $localRow['reminder_date'] ?? null;
        $declineCount    = (int) ($localRow['decline_count'] ?? 0);
        $brevoLocalTime  = $this->formatForLocalDb($brevoTs);

        $pdo->beginTransaction();
        try {
            $updateSql = sprintf(
                'UPDATE %s
                 SET email_campaign   = :email_campaign,
                     email_newsletter = :email_newsletter,
                     updated_at       = :updated_at,
                     brevo_sync_date  = GREATEST(NOW(), :sync_floor)
                 WHERE user_id = :user_id',
                $this->tables['permissions']
            );
            $pdo->prepare($updateSql)->execute([
                ':email_campaign'   => $emailCampaign,
                ':email_newsletter' => $emailNewsletter,
                ':updated_at'       => $brevoLocalTime,
                ':sync_floor'       => $brevoLocalTime,
                ':user_id'          => $userId,
            ]);

            $logSql = sprintf(
                'INSERT INTO %s
                    (user_id, email_campaign, email_newsletter, gsm_campaign_sms, gsm_campaign_call, reminder_date, decline_count, action_source, ip)
                 VALUES
                    (:user_id, :email_campaign, :email_newsletter, :gsm_campaign_sms, :gsm_campaign_call, :reminder_date, :decline_count, :action_source, :ip)',
                $this->tables['permissions_log']
            );
            $pdo->prepare($logSql)->execute([
                ':user_id'           => $userId,
                ':email_campaign'    => $emailCampaign,
                ':email_newsletter'  => $emailNewsletter,
                ':gsm_campaign_sms'  => $gsmSms,
                ':gsm_campaign_call' => $gsmCall,
                ':reminder_date'     => $reminderDate,
                ':decline_count'     => $declineCount,
                ':action_source'     => 'brevo_to_local',
                ':ip'                => null,
            ]);

            $pdo->commit();
            return true;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * custom_user_marketing_permissions_log tablosuna tek bir değişiklik logu yazar.
     *
     * @param array<string, mixed> $row
     */
    private function insertPermissionLog(array $row, string $actionSource, ?string $ip = null): bool
    {
        $pdo = $this->requirePdo();
        $sql = sprintf(
            'INSERT INTO %s
                (user_id, email_campaign, email_newsletter, gsm_campaign_sms, gsm_campaign_call, reminder_date, decline_count, action_source, ip)
             VALUES
                (:user_id, :email_campaign, :email_newsletter, :gsm_campaign_sms, :gsm_campaign_call, :reminder_date, :decline_count, :action_source, :ip)',
            $this->tables['permissions_log']
        );

        return $pdo->prepare($sql)->execute([
            ':user_id'           => (int) $row['user_id'],
            ':email_campaign'    => (int) !empty($row['email_campaign']),
            ':email_newsletter'  => (int) !empty($row['email_newsletter']),
            ':gsm_campaign_sms'  => (int) !empty($row['gsm_campaign_sms']),
            ':gsm_campaign_call' => (int) !empty($row['gsm_campaign_call']),
            ':reminder_date'     => $row['reminder_date'] ?? null,
            ':decline_count'     => (int) ($row['decline_count'] ?? 0),
            ':action_source'     => $actionSource,
            ':ip'                => $ip,
        ]);
    }

    /**
     * Tek bir değişiklik kaydını okunaklı "Önceki -> Yeni" Türkçe satırına dönüştürür.
     *
     * @param array<string, mixed> $change
     */
    private function formatChangeLine(array $change): string
    {
        $b = $change['before'];
        $a = $change['after'];

        if (isset($b['exists']) && $b['exists'] === false) {
            $beforeText = "Brevo'da yok";
        } else {
            $beforeText = sprintf(
                '%s: Kampanya(43)=%d, Bülten(51)=%d, Blacklist=%d',
                $b['target'] ?? '-',
                (int) ($b['email_campaign'] ?? 0),
                (int) ($b['email_newsletter'] ?? 0),
                !empty($b['email_blacklisted']) ? 1 : 0
            );
        }

        $afterText = sprintf(
            '%s: Kampanya(43)=%d, Bülten(51)=%d, Blacklist=%d',
            $a['target'] ?? '-',
            (int) ($a['email_campaign'] ?? 0),
            (int) ($a['email_newsletter'] ?? 0),
            !empty($a['email_blacklisted']) ? 1 : 0
        );

        $opsText = implode(', ', $change['operations'] ?? []);

        return sprintf(
            '[#%d %s] (%s) %s | ÖNCEKİ: %s -> YENİ: %s | İŞLEM: %s',
            (int) $change['user_id'],
            $change['email'],
            $change['direction'],
            $change['reason'],
            $beforeText,
            $afterText,
            $opsText
        );
    }

    /**
     * @param array<string, int>   $localPerms
     * @param array<string, mixed> $brevoContact
     * @return array<string, mixed>
     */
    private function buildUpdateContactPayload(array $localPerms, array $brevoContact): array
    {
        $currentListIds   = array_map('intval', $brevoContact['listIds'] ?? []);
        $emailBlacklisted = !empty($brevoContact['emailBlacklisted']);

        $listIdsToAdd    = [];
        $listIdsToUnlink = [];
        $hasAnyActive    = false;

        foreach ($this->getActiveListMap() as $column => $listId) {
            $wantActive = !empty($localPerms[$column]);
            $isInList   = in_array($listId, $currentListIds, true);

            if ($wantActive) {
                $hasAnyActive = true;
                if (!$isInList) {
                    $listIdsToAdd[] = $listId;
                }
            } elseif ($isInList) {
                $listIdsToUnlink[] = $listId;
            }
        }

        $payload = [];
        if (!empty($listIdsToAdd)) {
            $payload['listIds'] = $listIdsToAdd;
        }
        if (!empty($listIdsToUnlink)) {
            $payload['unlinkListIds'] = $listIdsToUnlink;
        }
        if ($emailBlacklisted && $hasAnyActive) {
            $payload['emailBlacklisted'] = false;
        }

        return $payload;
    }

    /**
     * @return array<string, int>
     */
    private function getActiveListMap(): array
    {
        $map = [];
        foreach (($this->mapping['lists'] ?? []) as $column => $listId) {
            if ($listId !== null) {
                $map[$column] = (int) $listId;
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $localRow
     * @return array<string, int>
     */
    private function extractPermissionsFromLocal(array $localRow): array
    {
        $permissions = [];
        foreach (array_keys($this->getActiveListMap()) as $column) {
            $permissions[$column] = (int) !empty($localRow[$column]);
        }

        return $permissions;
    }

    /**
     * @param array<string, int> $localPerms
     * @return array<int, int>
     */
    private function getTargetListIdsForPermissions(array $localPerms): array
    {
        $ids = [];
        foreach ($this->getActiveListMap() as $column => $listId) {
            if (!empty($localPerms[$column])) {
                $ids[] = $listId;
            }
        }

        return $ids;
    }

    private function resolveDefaultModifiedSince(): string
    {
        $pdo = $this->requirePdo();
        $sql = sprintf('SELECT MAX(brevo_sync_date) FROM %s', $this->tables['permissions']);
        $maxSync = $pdo->query($sql)->fetchColumn();

        if (is_string($maxSync) && $maxSync !== '') {
            $dt = (new DateTimeImmutable($maxSync, new DateTimeZone($this->localTimezone)))
                ->modify('-5 minutes')
                ->setTimezone(new DateTimeZone('UTC'));

            return $dt->format('Y-m-d\TH:i:s.000\Z');
        }

        return (new DateTimeImmutable('-24 hours', new DateTimeZone('UTC')))
            ->format('Y-m-d\TH:i:s.000\Z');
    }

    private function normalizeModifiedSince(string $value): string
    {
        $dt = new DateTimeImmutable($value, new DateTimeZone($this->localTimezone));

        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z');
    }

    private function parseTimestamp(?string $dateString, ?string $defaultTimezone = null): ?int
    {
        if ($dateString === null || trim($dateString) === '') {
            return null;
        }

        $tz = $defaultTimezone !== null ? new DateTimeZone($defaultTimezone) : null;
        $dt = new DateTimeImmutable($dateString, $tz);

        return $dt->getTimestamp();
    }

    private function formatForLocalDb(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new DateTimeZone($this->localTimezone))
            ->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $endpoint, ?array $payload = null): array
    {
        $method = strtoupper($method);
        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');

        // CANLI ORTAM KORUMASI 1: dryRun açıkken GET dışındaki hiçbir istek gönderilmez.
        if ($this->dryRun && $method !== 'GET') {
            return [
                'ok'      => true,
                'dry_run' => true,
                'blocked' => true,
                'method'  => $method,
                'url'     => $url,
                'payload' => $payload,
                'message' => 'Dry-run aktif: Canlı Brevo ortamına değiştirme isteği gönderilmedi.',
            ];
        }

        // CANLI ORTAM KORUMASI 2: Whitelist tanımlıysa yalnızca izinli test e-postalarına yazılabilir.
        if ($method !== 'GET' && !empty($this->allowedWriteEmails)) {
            $targetEmails = $this->extractTargetEmailsFromRequest($endpoint, $payload);
            $allowedSet   = array_map(static fn (string $e): string => strtolower(trim($e)), $this->allowedWriteEmails);

            $unauthorized = [];
            foreach ($targetEmails as $targetEmail) {
                if (!in_array(strtolower($targetEmail), $allowedSet, true)) {
                    $unauthorized[] = $targetEmail;
                }
            }

            if (empty($targetEmails) || !empty($unauthorized)) {
                return [
                    'ok'           => true,
                    'dry_run'      => true,
                    'blocked'      => true,
                    'reason'       => 'whitelist_guard',
                    'unauthorized' => $unauthorized,
                    'method'       => $method,
                    'url'          => $url,
                    'payload'      => $payload,
                    'message'      => 'Whitelist koruması: İzin verilen test mailleri dışındaki adrese yazma engellendi.',
                ];
            }
        }

        if ($this->apiKey === '') {
            return [
                'ok'     => false,
                'status' => 0,
                'error'  => 'Brevo API key tanımlı değil.',
            ];
        }

        $maxAttempts = 3;
        $rawBody     = false;
        $curlError   = '';
        $statusCode  = 0;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ch = curl_init($url);
            $headers = [
                'accept: application/json',
                'api-key: ' . $this->apiKey,
            ];

            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST  => $method,
                CURLOPT_TIMEOUT        => $this->timeout,
            ];

            if ($payload !== null) {
                $headers[] = 'content-type: application/json';
                $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE);
            }

            $options[CURLOPT_HTTPHEADER] = $headers;
            curl_setopt_array($ch, $options);

            $rawBody    = curl_exec($ch);
            $curlError  = curl_error($ch);
            $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            // Brevo rate limit (429) gelirse kısa bekleyip tekrar dene
            if ($statusCode === 429 && $attempt < $maxAttempts) {
                sleep($attempt * 2);
                continue;
            }
            break;
        }

        if ($rawBody === false) {
            return [
                'ok'     => false,
                'status' => $statusCode,
                'error'  => $curlError,
            ];
        }

        $decoded = json_decode($rawBody, true);

        return [
            'ok'     => $statusCode >= 200 && $statusCode < 300,
            'status' => $statusCode,
            'data'   => $decoded ?? $rawBody,
        ];
    }

    /**
     * Yazma isteğinin hedeflediği tüm e-posta adreslerini URL ve payload'dan çıkarır (whitelist kontrolü için).
     *
     * @param array<string, mixed>|null $payload
     * @return array<int, string>
     */
    private function extractTargetEmailsFromRequest(string $endpoint, ?array $payload): array
    {
        $emails = [];

        if (is_array($payload)) {
            if (!empty($payload['email']) && is_string($payload['email'])) {
                $emails[] = trim($payload['email']);
            }
            if (!empty($payload['emails']) && is_array($payload['emails'])) {
                foreach ($payload['emails'] as $email) {
                    if (is_string($email) && trim($email) !== '') {
                        $emails[] = trim($email);
                    }
                }
            }
            if (!empty($payload['jsonBody']) && is_array($payload['jsonBody'])) {
                foreach ($payload['jsonBody'] as $item) {
                    if (is_array($item) && !empty($item['email']) && is_string($item['email'])) {
                        $emails[] = trim($item['email']);
                    }
                }
            }
        }

        $cleanEndpoint = ltrim(explode('?', $endpoint, 2)[0], '/');
        if (preg_match('#^contacts/([^/]+)$#', $cleanEndpoint, $m) === 1) {
            $segment = rawurldecode($m[1]);
            if (!in_array($segment, ['lists', 'folders', 'attributes', 'import'], true) && str_contains($segment, '@')) {
                $emails[] = trim($segment);
            }
        }

        return array_values(array_unique($emails));
    }

    private function requirePdo(): PDO
    {
        if ($this->pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $this->dbConfig['host'],
                $this->dbConfig['port'],
                $this->dbConfig['dbname'],
                $this->dbConfig['charset']
            );
            $this->pdo = new PDO($dsn, $this->dbConfig['user'], $this->dbConfig['password'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        }

        return $this->pdo;
    }
}
