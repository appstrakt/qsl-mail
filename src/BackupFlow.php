<?php
declare(strict_types=1);

namespace QslMail;

/** Admin page for backup and restore (/sicherung). */
trait BackupFlow
{
    /** True when the browser sent this request from another site. */
    public bool $crossSite = false;
    /** True when PHP dropped the whole POST body because it exceeded post_max_size. */
    public bool $postTooLarge = false;

    private static function isBackupPath(string $path): bool
    {
        return $path === '/sicherung' || str_starts_with($path, '/sicherung/');
    }

    private function handleBackupRoute(string $method, string $path, array $query, array $post, array $files): ?Response
    {
        $actions = ['/sicherung/erstellen', '/sicherung/teil', '/sicherung/pruefen', '/sicherung/wiederherstellen', '/sicherung/abbrechen'];
        if (!(($method === 'GET' && $path === '/sicherung') || ($method === 'POST' && in_array($path, $actions, true)))) {
            return null;
        }
        if (!$this->isAdmin()) {
            return $this->accessDenied(I18n::t('msg.admin_only'), 403);
        }
        if ($method === 'POST' && $this->crossSite) {
            return $this->accessDenied(I18n::t('msg.csrf'), 403);
        }
        $query = array_filter($query, 'is_string');
        $post = array_filter($post, 'is_string');
        $stationId = (int) ($query['station_id'] ?? $post['station_id'] ?? 0);
        $this->consentReturn = '/sicherung';
        $backup = new Backup($this->store);
        $user = $this->session?->user;
        $owner = $this->session?->idHash ?? 'off';
        $id = $query['pruefung'] ?? $post['pruefung'] ?? '';
        $url = fn(array $params = []): string => $this->backupUrl('/sicherung', $stationId, $params);
        $page = fn(?string $error = null, int $status = 200, ?string $notice = null, ?array $staged = null): Response => $this->backupPage($stationId, $staged, $id, $notice, $error, $status);
        @set_time_limit(0);

        if ($method === 'GET') {
            $backup->cleanUp();
            $notice = match ($query['meldung'] ?? '') {
                'wiederhergestellt' => I18n::t('backup.restored'),
                'abgebrochen' => I18n::t('backup.cancelled'),
                default => null,
            };
            if ($id === '') {
                return $page(null, 200, $notice);
            }
            $staged = $backup->staged($id, $owner);
            return $staged === null ? $page(I18n::t('backup.error.expired'), 410) : $page(null, 200, null, $staged);
        }

        try {
            if ($this->postTooLarge) {
                throw new BackupError('too_large');
            }
            switch ($path) {
                case '/sicherung/erstellen':
                    $file = $backup->create();
                    $this->auth?->log('backup_created', (string) $user?->username);
                    $response = new Response(200, '', [
                        'Content-Type' => 'application/zip',
                        'Content-Disposition' => 'attachment; filename="qsl-mail-sicherung-' . gmdate('Y-m-d-His') . '.zip"',
                        'Content-Length' => (string) filesize($file),
                        'Cache-Control' => 'no-store',
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
                    $response->tempFile = $file;
                    return $response;

                case '/sicherung/teil':
                    $part = self::backupUpload($files['part'] ?? null);
                    $offset = $post['offset'] ?? '';
                    $backup->appendChunk($post['upload'] ?? '', ctype_digit($offset) ? (int) $offset : -1, $part);
                    return new Response(200, '{"ok":true}', ['Content-Type' => 'application/json']);

                case '/sicherung/pruefen':
                    $chunked = isset($post['upload']);
                    $archive = $chunked ? $backup->chunkedUpload($post['upload']) : self::backupUpload($files['archive'] ?? null);
                    try {
                        $staged = $backup->stage($archive, $owner, $this->auth?->localDirectory() !== null);
                    } finally {
                        if ($chunked) {
                            @unlink($archive);
                        }
                    }
                    return Response::redirect($url(['pruefung' => $staged]));

                case '/sicherung/abbrechen':
                    $backup->discard($id, $owner);
                    return Response::redirect($url(['meldung' => 'abgebrochen']));

                default:
                    $staged = $backup->staged($id, $owner);
                    if ($staged === null) {
                        throw new BackupError('expired');
                    }
                    if (($post['bestaetigt'] ?? '') !== '1') {
                        return $page(I18n::t('backup.error.confirm'), 422, null, $staged);
                    }
                    ignore_user_abort(true);
                    $backup->restore($id, $owner);
                    $this->store->migrateDesignLibrary($this->config->defaultDesign);
                    $this->store->syncSharedCards();
                    if ($this->auth !== null) {
                        $this->auth->log('backup_restored', (string) $user?->username, gmdate('c', $staged['created']));
                        $this->session = null;
                        return Response::redirect($this->localUrl('/anmelden?wiederhergestellt=1&weiter=' . rawurlencode('/sicherung')));
                    }
                    return Response::redirect($url(['meldung' => 'wiederhergestellt']));
            }
        } catch (BackupError $exc) {
            $message = I18n::t('backup.error.' . $exc->getMessage());
            $status = in_array($exc->getMessage(), ['create', 'storage', 'restore'], true) ? 500 : 422;
            if ($path === '/sicherung/teil') {
                return new Response($status, (string) json_encode(['error' => $message]), ['Content-Type' => 'application/json']);
            }
            return $page($message, $status);
        }
    }

    private static function backupUpload(mixed $file): string
    {
        $code = is_array($file) ? ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
            throw new BackupError('too_large');
        }
        if ($code === UPLOAD_ERR_NO_FILE) {
            throw new BackupError('missing');
        }
        $path = (string) ($file['tmp_name'] ?? '');
        if ($code !== UPLOAD_ERR_OK || $path === '' || !is_file($path)) {
            throw new BackupError('upload');
        }
        return $path;
    }

    private function backupUrl(string $path, int $stationId, array $params = []): string
    {
        if ($stationId > 0) {
            $params['station_id'] = $stationId;
        }
        if ($this->languageExplicit) {
            $params['lang'] = $this->languageCode;
        }
        return $this->localUrl($path . ($params !== [] ? '?' . http_build_query($params) : ''));
    }

    private static function iniBytes(string $key): int
    {
        $value = trim((string) ini_get($key));
        $number = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function backupPage(int $stationId, ?array $staged, string $id, ?string $notice, ?string $error, int $status): Response
    {
        $limits = array_filter([self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size') - 65536], static fn(int $n): bool => $n > 0);
        $urls = [];
        foreach (['erstellen', 'teil', 'pruefen', 'wiederherstellen', 'abbrechen'] as $action) {
            $urls[$action] = $this->backupUrl('/sicherung/' . $action, $stationId);
        }
        $response = Response::html($this->render('backup', [
            'station_id' => $stationId,
            'counts' => $this->store->dataCounts(),
            'staged' => $staged,
            'staged_id' => $id,
            'urls' => $urls,
            'with_login' => $this->auth !== null,
            'chunk_bytes' => min(4 * 1048576, ...array_values($limits ?: [1048576])),
            'notice' => $notice,
            'error' => $error,
        ]), $status);
        $response->headers += ['Cache-Control' => 'no-store', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'same-origin'];
        return $response;
    }
}
