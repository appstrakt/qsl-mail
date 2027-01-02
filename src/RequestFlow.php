<?php
declare(strict_types=1);

namespace QslMail;

/** Public QSL requests (/request) and their handling by the owner (/anfragen). */
trait RequestFlow
{
    /** Address of the visitor, used only for rate limiting. */
    public string $clientIp = '';

    public function requestsEnabled(): bool
    {
        return $this->store->getGlobalSetting(QslRequest::SETTING_REQUESTS_ENABLED, '1') === '1';
    }

    public function requestTolerance(): int
    {
        $value = (int) $this->store->getGlobalSetting(QslRequest::SETTING_REQUEST_TOLERANCE, (string) QslRequest::DEFAULT_TOLERANCE);
        return max(0, min(QslRequest::MAX_TOLERANCE, $value));
    }

    private function requestAuto(): bool
    {
        return $this->store->getSetting(QslRequest::SETTING_REQUEST_AUTO, '1') === '1';
    }

    private static function isRequestPath(string $path): bool
    {
        return preg_match('#^/request(?:/[A-Za-z0-9_-]+)?$#', $path) === 1;
    }

    private function handleRequestRoute(string $method, string $path, array $query, array $post, array $files, ?string $acceptLanguage): Response
    {
        $query = array_filter($query, 'is_string');
        $post = array_filter($post, 'is_string');
        [$lang, $explicit] = $this->resolveConfirmLang($query, $post, $acceptLanguage);
        $this->useConfirmHelpLanguage($lang);
        $r = RequestI18n::messages($lang);
        $token = substr($path, strlen('/request/')) ?: '';
        $page = fn(array $context, int $status = 200): Response => $this->requestResponse($lang, !$explicit && $method === 'GET', $path, $context, $status);

        if (!$this->requestsEnabled()) {
            return $page(['state' => 'disabled'], $method === 'GET' ? 200 : 403);
        }
        try {
            if ($token === '') {
                return $method === 'POST' ? $this->searchRequest($post, $lang, $r, $page) : $page(['state' => 'form']);
            }
            $request = $this->openRequest($token);
            if ($request === null) {
                return $page(['state' => 'form', 'error' => $r['expired']], 404);
            }
            if ($method === 'POST' && $request['status'] === QslRequest::STATUS_MATCHED) {
                return $this->submitRequest($request, $token, $files, $lang, $r, $page);
            }
            return $this->requestStatePage($request, $token, $page);
        } catch (\Throwable) {
            return $page(['state' => 'form', 'error' => $r['later']], 503);
        } finally {
            if ($this->auth !== null) {
                $this->deactivateAccount();
            }
        }
    }

    private function requestResponse(string $lang, bool $auto, string $path, array $context, int $status): Response
    {
        $this->consentReturn = $path . ($auto ? '' : '?lang=' . $lang);
        $html = $this->render('request', array_merge(
            $this->confirmLangContext($lang, $auto, $path),
            ['r' => RequestI18n::messages($lang), 'form_action' => $this->localUrl($path . '?lang=' . $lang), 'start_url' => $this->localUrl('/request?lang=' . $lang)],
            $context,
        ));
        return new Response($status, $html, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Vary' => 'Accept-Language',
            'Cache-Control' => 'no-store',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    private function searchRequest(array $post, string $lang, array $r, \Closure $page): Response
    {
        $values = QslRequest::input($post);
        [$input, $invalid] = QslRequest::validate($values);
        if ($input === null) {
            $error = $invalid === 'missing' ? $r['missing'] : str_replace('%s', $r[$invalid], $r['invalid']);
            return $page(['state' => 'form', 'values' => $values, 'error' => $error, 'invalid' => $invalid], 422);
        }
        $allowed = $this->store->takeRequestQuota([
            'ip' => QslRequest::clientKey($this->clientIp),
            'pair' => $input['call'] . '|' . $input['target'],
            'target' => $input['target'],
            'all' => '*',
        ]);
        if (!$allowed) {
            return $page(['state' => 'form', 'values' => $values, 'error' => $r['limited']], 429);
        }
        [$match, $failed] = $this->findRequestMatch($input);
        if ($match === null) {
            return $failed
                ? $page(['state' => 'form', 'values' => $values, 'error' => $r['later']], 503)
                : $page(['state' => 'form', 'values' => $values, 'error' => $r['miss'], 'miss' => true]);
        }
        $this->activateRequestAccount($match['account']);
        if ($this->store->qslRequestExists($match['account'], (int) $match['qso']['id'])) {
            return $page(['state' => 'done', 'message' => $r['duplicate']]);
        }
        $token = $this->store->createQslRequest($match['station'], $match['qso'], $input);
        return Response::redirect($this->localUrl('/request/' . $token . '?lang=' . $lang));
    }

    /** @return array<int, string> account id => callsign of the user */
    private function requestAccounts(): array
    {
        if ($this->auth === null) {
            return [Store::LEGACY_ACCOUNT_ID => ''];
        }
        $source = $this->auth->mode === Auth::MODE_WAVELOG ? WavelogUserDirectory::SOURCE : LocalUserDirectory::SOURCE;
        return array_column($this->store->requestAccounts($source), 'call', 'id');
    }

    private function activateRequestAccount(int $accountId): void
    {
        $this->activateAccount($accountId, $this->auth === null);
    }

    /** @return array{0:?array{account:int,station:int,qso:array,distance:int},1:bool} */
    private function findRequestMatch(array $input): array
    {
        $tolerance = $this->requestTolerance();
        // One spare day on each side keeps the result independent of how Wavelog reads the bounds.
        $since = gmdate('Y-m-d', $input['at'] - $tolerance * 60 - 86400);
        $until = gmdate('Y-m-d', $input['at'] + $tolerance * 60 + 86400);
        $best = null;
        $failed = false;
        $budget = QslRequest::STATION_REFRESH_BUDGET;
        $accounts = $this->requestAccounts();
        // Users whose own callsign matches come first, so the refresh budget cannot starve them.
        uksort($accounts, static fn(int $a, int $b): int => ($accounts[$b] === $input['target']) <=> ($accounts[$a] === $input['target']) ?: $a <=> $b);
        foreach ($accounts as $accountId => $userCall) {
            $this->activateRequestAccount($accountId);
            if ($this->wavelog === null) {
                continue;
            }
            $own = $userCall === $input['target'];
            $known = $this->store->knownStationCalls();
            if (!$own && $this->auth !== null && !in_array($input['target'], $known['calls'] ?? [], true)) {
                if (($known !== null && $known['at'] > time() - QslRequest::STATION_CALLS_TTL) || $budget-- <= 0) {
                    continue;
                }
            }
            try {
                $stations = $this->wavelog->listStations();
                $this->store->rememberStationCalls($stations);
                $ids = [];
                $all = [];
                foreach ($stations as $station) {
                    $id = is_array($station) ? (int) ($station['id'] ?? 0) : 0;
                    if ($id <= 0) {
                        continue;
                    }
                    $all[] = $id;
                    if (QslRequest::callsign($station['callsign'] ?? null) === $input['target']) {
                        $ids[] = $id;
                    }
                }
                if ($ids === [] && $own) {
                    $ids = $all;
                }
                foreach ($ids as $id) {
                    foreach ($this->wavelog->findQsos($id, $input['call'], $since, $until) as $qso) {
                        if ((int) ($qso['id'] ?? 0) <= 0 || (int) ($qso['station_id'] ?? $id) !== $id) {
                            continue;
                        }
                        $distance = QslRequest::distance($input, $qso, $tolerance);
                        if ($distance !== null && ($best === null || $distance < $best['distance'])) {
                            $best = ['account' => $accountId, 'station' => $id, 'qso' => $qso, 'distance' => $distance];
                        }
                    }
                }
            } catch (WavelogError $exc) {
                if ($own || in_array($input['target'], $known['calls'] ?? [], true) || $this->auth === null) {
                    // A refused token or filter must look like any other miss.
                    $failed = $failed || $exc->statusCode === null || $exc->statusCode === 429 || $exc->statusCode >= 500;
                }
            }
        }
        return [$best, $failed];
    }

    private function openRequest(string $token): ?array
    {
        $request = preg_match('/^[0-9a-f]{40}$/', $token) === 1 ? $this->store->qslRequestByToken($token) : null;
        if ($request === null || !array_key_exists($request['account_id'], $this->requestAccounts())) {
            return null;
        }
        $age = time() - ($request['status'] === QslRequest::STATUS_MATCHED ? $request['created_at'] : $request['submitted_at']);
        if ($age > ($request['status'] === QslRequest::STATUS_MATCHED ? QslRequest::TICKET_SECONDS : 86400)) {
            return null;
        }
        $this->activateRequestAccount($request['account_id']);
        return $request;
    }

    private function requestStatePage(array $request, string $token, \Closure $page, ?string $error = null, int $status = 200): Response
    {
        $context = ['input' => $request['input'], 'error' => $error];
        return match ($request['status']) {
            QslRequest::STATUS_MATCHED => $page($context + ['state' => 'matched'], $status),
            QslRequest::STATUS_SENT => $page($context + ['state' => 'sent'], $status),
            default => $page($context + ['state' => 'queued'], $status),
        };
    }

    private function submitRequest(array $request, string $token, array $files, string $lang, array $r, \Closure $page): Response
    {
        $t = ConfirmI18n::messages($lang);
        $bytes = '';
        $card = $files['card'] ?? null;
        $code = is_array($card) ? ($card['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
            return $this->requestStatePage($request, $token, $page, $t['err_upload_too_large'], 422);
        }
        if ($code !== UPLOAD_ERR_NO_FILE) {
            $bytes = $code === UPLOAD_ERR_OK ? (string) @file_get_contents((string) ($card['tmp_name'] ?? '')) : '';
            try {
                $this->validateUpload(is_string($card['type'] ?? null) ? $card['type'] : null, $bytes, $t);
                if (QslRequest::imageExtension($bytes) === '') {
                    throw new \RuntimeException($t['err_upload_format']);
                }
            } catch (\RuntimeException $exc) {
                return $this->requestStatePage($request, $token, $page, $exc->getMessage(), 422);
            }
        }
        if ($this->store->qslRequestExists($request['account_id'], $request['qso_id'])) {
            return $page(['state' => 'done', 'message' => $r['duplicate']]);
        }
        if (!$this->store->takeRequestQuota(['email' => strtolower($request['input']['email']), 'account' => (string) $request['account_id']])) {
            return $this->requestStatePage($request, $token, $page, $r['limited'], 429);
        }
        $reason = !$this->requestAuto() ? 'manual' : ($this->store->qsoAlreadySent($request['qso_id']) ? 'already' : '');
        $upload = $bytes !== '' ? $this->store->storeRequestUpload($bytes) : '';
        $claimed = $this->store->moveQslRequest($request['id'], QslRequest::STATUS_MATCHED, $reason === '' ? QslRequest::STATUS_SENDING : QslRequest::STATUS_PENDING, [
            'reason' => $reason, 'submitted_at' => time(), 'upload_name' => $upload,
        ]);
        if (!$claimed) {
            $this->store->dropStoredUpload($upload);
            return $page(['state' => 'done', 'message' => $r['duplicate']]);
        }
        $this->notifyAccount((int) $request['account_id'], Store::NOTICE_REQUESTED, (string) ($request['input']['call'] ?? ''));
        if ($reason === '') {
            $this->deliverRequest($this->store->qslRequest($request['id']), '');
        }
        return Response::redirect($this->localUrl('/request/' . $token . '?lang=' . $lang));
    }

    /** The chosen default card; without one the card the preview would show. */
    private function requestDesignKey(int $stationId): string
    {
        $default = $this->store->defaultDesign($stationId);
        if ($default !== null && $default['available']) {
            return $default['key'];
        }
        return $this->preselectedDesignKey($stationId) ?? self::STANDARD_DESIGN_KEY;
    }

    /** Sends a claimed request. Returns '' on success, else the error, and the request waits for the owner. */
    private function deliverRequest(array $request, string $designKey): string
    {
        $stationId = $request['station_id'];
        $path = $request['upload_name'] !== '' ? $this->store->uploadPath($request['upload_name']) : '';
        $upload = $path !== '' && is_file($path) ? (string) file_get_contents($path) : '';
        $outcome = ['token' => '', 'email' => (string) $request['input']['email'], 'received' => $upload !== ''];
        $error = '';
        try {
            $client = $this->requireWavelog();
            $client->ensureSupportedVersion($client->listStations());
            $station = $this->withStationQth($client->getStation($stationId), $stationId);
            $qso = $client->getQso($request['qso_id']);
            if (QslRequest::callsign($qso['call'] ?? null) !== $request['input']['call']) {
                throw new \RuntimeException(I18n::t('requests.changed'));
            }
            $design = $this->resolveDesign($designKey !== '' ? $designKey : $this->requestDesignKey($stationId), $stationId, $station);
            $designBytes = $design !== null ? @file_get_contents($design['path']) : false;
            if ($design === null || !is_string($designBytes) || $designBytes === '') {
                throw new \RuntimeException(I18n::t('msg.design_unavailable'));
            }
            $runId = $this->store->startRun($stationId, $design['design_id'], $design['name']);
            try {
                [, , $failed] = $this->sendRun($client, $station, $stationId, [$request['qso_id']], $this->resolveSendTemplate([]), $design, $designBytes, $runId, $this->layoutFor($design, $stationId), $outcome);
            } finally {
                $this->store->finishRun($runId);
            }
            $error = implode('; ', $failed);
        } catch (\Throwable $exc) {
            $error = $exc->getMessage();
        }
        if ($outcome['token'] === '') {
            $this->store->moveQslRequest($request['id'], QslRequest::STATUS_SENDING, QslRequest::STATUS_PENDING, ['reason' => 'failed']);
            return $error !== '' ? $error : I18n::t('requests.failed');
        }
        $this->store->moveQslRequest($request['id'], QslRequest::STATUS_SENDING, QslRequest::STATUS_SENT, ['send_token' => $outcome['token'], 'reason' => '']);
        if ($upload !== '') {
            try {
                $this->store->saveUpload($outcome['token'], 'anfrage.' . pathinfo($path, PATHINFO_EXTENSION), $upload);
                $this->store->dropRequestUpload($request['id']);
                $record = $this->store->getByToken($outcome['token']);
                $this->logForRecord($record, Store::EVENT_REPLY_RECEIVED, 'Gegenkarte mit QSL-Anfrage hochgeladen');
                $this->notifyAccount((int) ($record['account_id'] ?? $request['account_id']), Store::NOTICE_RECEIVED, (string) ($record['callsign'] ?? $request['input']['call'] ?? ''));
                $this->confirmInWavelog($record);
            } catch (\Throwable) {
                // The mail is out; the requester can still confirm through its link.
            }
        }
        return '';
    }

    private function requestsPage(array $query): Response
    {
        $this->store->releaseStuckQslRequests();
        $designs = [];
        $pending = [];
        foreach ($this->store->qslRequests(true) as $request) {
            $id = $request['station_id'];
            if (!isset($designs[$id])) {
                $station = $this->tryLoadStation($id);
                $designs[$id] = ['choices' => $this->designChoices($id, $station), 'key' => $this->requestDesignKey($id)];
            }
            $lock = $this->store->callsignLock((string) ($request['input']['call'] ?? ''));
            $pending[] = $request + [
                'summary' => self::qsoSummaryFromArray($request['qso']),
                'designs' => $designs[$id],
                'email_locked' => $lock !== null && $lock['locked'],
            ];
        }
        $done = array_map(function (array $row): array {
            $lock = $this->store->callsignLock((string) ($row['input']['call'] ?? ''));
            return $row + [
                'summary' => self::qsoSummaryFromArray($row['qso']),
                'email_locked' => $lock !== null && $lock['locked'],
            ];
        }, $this->store->qslRequests(false, 30));
        $code = is_string($query['meldung'] ?? null) ? $query['meldung'] : '';
        $ok = in_array($code, ['saved', 'sent', 'rejected'], true);
        $bad = in_array($code, ['gone', 'failed', 'bad_tolerance', 'bad_teaser_url'], true);
        return Response::html($this->render('requests', [
            'station_id' => (int) ($query['station_id'] ?? 0),
            'enabled' => $this->requestsEnabled(),
            'auto' => $this->requestAuto(),
            'tolerance' => $this->requestTolerance(),
            'is_admin' => $this->isAdmin(),
            'teaser_enabled' => LandingTeaser::enabled($this->store),
            'teaser_url' => LandingTeaser::url($this->store),
            'public_url' => $this->config->resolvedPublicBaseUrl() . '/request',
            'pending' => $pending,
            'done' => $done,
            'notice' => $ok ? I18n::t('requests.msg_' . $code) : null,
            'error' => $bad ? I18n::t('requests.msg_' . $code, QslRequest::MAX_TOLERANCE) : null,
        ]));
    }

    private function requestsAction(string $action, array $post): Response
    {
        $post = array_filter($post, 'is_string');
        $stationId = (int) ($post['station_id'] ?? 0);
        $back = fn(string $code): Response => Response::redirect($this->localUrl('/anfragen?meldung=' . $code . ($stationId > 0 ? '&station_id=' . $stationId : '')));
        $on = ($post['enabled'] ?? '') === '1' ? '1' : '0';
        if ($action === 'automatik') {
            $this->store->setSetting(QslRequest::SETTING_REQUEST_AUTO, $on);
            return $back('saved');
        }
        if ($action === 'teaser') {
            if (!$this->isAdmin()) {
                return $this->accessDenied(I18n::t('msg.admin_only'), 403);
            }
            $url = trim($post['url'] ?? '');
            if ($url !== '' && !LandingTeaser::validUrl($url)) {
                return $back('bad_teaser_url');
            }
            $this->store->setGlobalSetting(LandingTeaser::SETTING_ENABLED, $on);
            if ($url === '' || $url === LandingTeaser::DEFAULT_URL) {
                $this->store->deleteGlobalSetting(LandingTeaser::SETTING_URL);
            } else {
                $this->store->setGlobalSetting(LandingTeaser::SETTING_URL, $url);
            }
            return $back('saved');
        }
        if ($action === 'system') {
            if (!$this->isAdmin()) {
                return $this->accessDenied(I18n::t('msg.admin_only'), 403);
            }
            $tolerance = trim($post['tolerance'] ?? '');
            if (!ctype_digit($tolerance) || (int) $tolerance > QslRequest::MAX_TOLERANCE) {
                return $back('bad_tolerance');
            }
            $this->store->setGlobalSetting(QslRequest::SETTING_REQUESTS_ENABLED, $on);
            $this->store->setGlobalSetting(QslRequest::SETTING_REQUEST_TOLERANCE, (string) (int) $tolerance);
            return $back('saved');
        }
        $request = $this->store->qslRequest((int) ($post['id'] ?? 0));
        if ($request === null || $request['status'] !== QslRequest::STATUS_PENDING) {
            return $back('gone');
        }
        if ($action === 'ablehnen') {
            if (!$this->store->moveQslRequest($request['id'], QslRequest::STATUS_PENDING, QslRequest::STATUS_REJECTED)) {
                return $back('gone');
            }
            $this->store->dropRequestUpload($request['id']);
            return $back('rejected');
        }
        $design = self::designKey($post['design'] ?? null);
        if ($design === '') {
            return $back('failed');
        }
        if (!$this->store->moveQslRequest($request['id'], QslRequest::STATUS_PENDING, QslRequest::STATUS_SENDING, ['submitted_at' => time()])) {
            return $back('gone');
        }
        return $back($this->deliverRequest($request, $design) === '' ? 'sent' : 'failed');
    }

    private function requestUpload(int $id): Response
    {
        $name = (string) ($this->store->qslRequest($id)['upload_name'] ?? '');
        $path = $this->store->uploadPath($name);
        if ($name === '' || !is_file($path)) {
            return new Response(404, '');
        }
        $type = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][pathinfo($name, PATHINFO_EXTENSION)] ?? 'application/octet-stream';
        return new Response(200, (string) file_get_contents($path), ['Content-Type' => $type, 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
