<?php
declare(strict_types=1);

namespace QslMail;

/**
 * Callsign popup: QSO data, owner data, confirmation and upload status,
 * manual email and a lock against later automatic address changes.
 */
trait CallsignDesk
{
    /** @var list<string> */
    private const OWNER_QSO_KEYS = [
        'name', 'first_name', 'last_name', 'fname', 'qth', 'gridsquare', 'country',
        'state', 'cnty', 'dxcc', 'email', 'qsl_via',
    ];

    /** @var list<string> */
    private const QSO_SKIP_KEYS = [
        'id', 'station_id', 'call', 'email', 'name', 'first_name', 'last_name', 'fname',
        'qth', 'gridsquare', 'country', 'state', 'cnty', 'dxcc',
    ];

    private function callsignInfo(array $query): Response
    {
        try {
            $payload = $this->callsignPayload(
                (int) ($query['qso_id'] ?? 0),
                (int) ($query['station_id'] ?? 0),
                trim((string) ($query['token'] ?? '')),
                (int) ($query['request_id'] ?? 0),
            );
        } catch (\Throwable $exc) {
            return $this->jsonResponse(['ok' => false, 'error' => $exc->getMessage()], 404);
        }
        return $this->jsonResponse($payload);
    }

    private function callsignStatus(array $post): Response
    {
        if (!self::toBool($post['bestaetigt'] ?? false)) {
            return $this->jsonResponse(['ok' => false, 'need_confirm' => true, 'error' => I18n::t('popup.need_confirm')], 409);
        }
        try {
            $context = $this->callsignContext(
                (int) ($post['qso_id'] ?? 0),
                (int) ($post['station_id'] ?? 0),
                trim((string) ($post['token'] ?? '')),
                (int) ($post['request_id'] ?? 0),
            );
        } catch (\Throwable $exc) {
            return $this->jsonResponse(['ok' => false, 'error' => $exc->getMessage()], 404);
        }
        $send = $context['send'];
        if ($send === null) {
            return $this->jsonResponse(['ok' => false, 'error' => I18n::t('popup.no_send')], 422);
        }
        $token = (string) $send['token'];
        $action = (string) ($post['aktion'] ?? '');
        $qsoId = (int) $context['qso']['id'];
        try {
            if ($action === 'confirm_open') {
                $this->patchWavelogIfPossible($qsoId, [
                    'qsl_rcvd' => 'N',
                    'qsl_rcvd_via' => '',
                    'qslrdate' => '',
                ]);
                $this->store->reopenConfirmation($token);
            } elseif ($action === 'confirm_set') {
                $this->confirmInWavelog($this->store->getOwnByToken($token) ?? $send);
            } elseif ($action === 'upload_clear') {
                $this->store->clearUpload($token);
                if (!empty($send['confirmed_at']) || self::sendIsTnx($send)) {
                    $this->store->reopenConfirmation($token);
                    $this->patchWavelogIfPossible($qsoId, [
                        'qsl_rcvd' => 'N',
                        'qsl_rcvd_via' => '',
                        'qslrdate' => '',
                    ]);
                }
            } elseif ($action === 'send_reset') {
                $this->patchWavelogIfPossible($qsoId, [
                    'qsl_sent' => 'N',
                    'qsl_sent_via' => '',
                    'qslsdate' => '',
                    'qsl_rcvd' => 'N',
                    'qsl_rcvd_via' => '',
                    'qslrdate' => '',
                ]);
                $this->store->cancelSend($token);
            } else {
                return $this->jsonResponse(['ok' => false, 'error' => I18n::t('popup.bad_action')], 422);
            }
        } catch (\Throwable $exc) {
            return $this->jsonResponse(['ok' => false, 'error' => $exc->getMessage()], 502);
        }
        return $this->jsonResponse($this->callsignPayload(
            $qsoId,
            (int) $context['station_id'],
            '',
            (int) ($post['request_id'] ?? 0),
        ));
    }

    private function callsignEmail(array $post): Response
    {
        $email = EmailResolve::normalizeEmail($post['email'] ?? null);
        if ($email === null) {
            return $this->jsonResponse(['ok' => false, 'error' => I18n::t('popup.bad_email')], 422);
        }
        try {
            $context = $this->callsignContext(
                (int) ($post['qso_id'] ?? 0),
                (int) ($post['station_id'] ?? 0),
                trim((string) ($post['token'] ?? '')),
                (int) ($post['request_id'] ?? 0),
            );
        } catch (\Throwable $exc) {
            return $this->jsonResponse(['ok' => false, 'error' => $exc->getMessage()], 404);
        }
        $qso = $context['qso'];
        $callsign = Store::callsignKey((string) ($qso['call'] ?? ''));
        $matches = $this->qsosForCallsign($callsign, $qso);
        $apply = (string) ($post['apply_all'] ?? '');
        if (count($matches) > 1 && $apply !== '1' && $apply !== '0') {
            return $this->jsonResponse([
                'ok' => false,
                'ask_all' => true,
                'matches' => count($matches),
                'callsign' => $callsign,
                'email' => $email,
            ]);
        }
        $targets = ($apply === '1' || count($matches) <= 1) ? $matches : [$qso];
        foreach ($targets as $target) {
            $this->store->saveCallbookLookup(
                (int) $target['id'],
                $callsign,
                $email,
                'manual',
            );
        }
        $lock = $this->store->callsignLock($callsign);
        if ($lock !== null && $lock['locked']) {
            $this->store->saveCallsignLock($callsign, $email, true);
        }
        $payload = $this->callsignPayload((int) $qso['id'], (int) $context['station_id'], '', (int) ($post['request_id'] ?? 0));
        $payload['offer_lock'] = true;
        $payload['updated'] = count($targets);
        return $this->jsonResponse($payload);
    }

    private function callsignLockAction(array $post): Response
    {
        try {
            $context = $this->callsignContext(
                (int) ($post['qso_id'] ?? 0),
                (int) ($post['station_id'] ?? 0),
                trim((string) ($post['token'] ?? '')),
                (int) ($post['request_id'] ?? 0),
            );
        } catch (\Throwable $exc) {
            return $this->jsonResponse(['ok' => false, 'error' => $exc->getMessage()], 404);
        }
        $qso = $context['qso'];
        $callsign = Store::callsignKey((string) ($qso['call'] ?? ''));
        $wantLock = self::toBool($post['locked'] ?? false);
        if ($wantLock) {
            [$email] = $this->partnerEmail($qso);
            $posted = EmailResolve::normalizeEmail($post['email'] ?? null);
            $email = $posted ?? $email;
            if ($email === null) {
                return $this->jsonResponse(['ok' => false, 'error' => I18n::t('popup.need_email')], 422);
            }
            $this->store->saveCallsignLock($callsign, $email, true);
            foreach ($this->qsosForCallsign($callsign, $qso) as $target) {
                $this->store->saveCallbookLookup((int) $target['id'], $callsign, $email, 'manual');
            }
        } else {
            $this->store->clearCallsignLock($callsign);
        }
        return $this->jsonResponse($this->callsignPayload(
            (int) $qso['id'],
            (int) $context['station_id'],
            '',
            (int) ($post['request_id'] ?? 0),
        ));
    }

    /** @return array{0:?string,1:?string,2:bool,3:bool} email, source, pending, locked */
    private function partnerEmail(array $qso): array
    {
        $callsign = Store::callsignKey((string) ($qso['call'] ?? ''));
        $lock = $callsign !== '' ? $this->store->callsignLock($callsign) : null;
        if ($lock !== null && $lock['locked']) {
            $lockedEmail = EmailResolve::normalizeEmail($lock['email']);
            if ($lockedEmail !== null) {
                return [$lockedEmail, 'lock', false, true];
            }
        }
        $cached = $this->cachedCallbook($qso);
        if ($cached !== null && ($cached[1] ?? '') === 'manual' && $cached[0] !== null) {
            return [$cached[0], 'manual', false, false];
        }
        [$email, $source, $pending] = $this->emailForStartPage($qso);
        return [$email, $source, $pending, false];
    }

    /** @return array<string, mixed> */
    private function callsignPayload(int $qsoId, int $stationId, string $token, int $requestId): array
    {
        $context = $this->callsignContext($qsoId, $stationId, $token, $requestId);
        $qso = $context['qso'];
        $send = $context['send'];
        $contact = $this->resolveContactNames($qso, false, null, false);
        [$email, $source, $pending, $locked] = $this->partnerEmail($qso);
        $callsign = Store::callsignKey((string) ($qso['call'] ?? ''));
        $qsoRows = $this->qsoRows($qso);
        $status = $send !== null
            ? (string) ($send['status'] ?? (!empty($send['confirmed_at']) ? Store::STATUS_CONFIRMED : Store::STATUS_SENT))
            : '';
        $failed = $send !== null && ($status === Store::STATUS_FAILED || $status === Store::STATUS_PENDING);
        $confirmed = $send !== null && !$failed && (!empty($send['confirmed_at']) || $status === Store::STATUS_CONFIRMED);
        $uploaded = $send !== null && !$failed && !empty($send['uploaded_at']) && !empty($send['upload_name']);
        return [
            'ok' => true,
            'qso_id' => (int) ($qso['id'] ?? 0),
            'station_id' => (int) $context['station_id'],
            'token' => $send !== null ? (string) $send['token'] : '',
            'request_id' => $requestId,
            'callsign' => $callsign,
            'owner' => $this->ownerRows($qso, $contact, $email, $source),
            'fields' => $qsoRows['core'],
            'fields_after_rst' => $qsoRows['after'],
            'email' => $email,
            'email_source' => $source,
            'email_pending' => $pending,
            'locked' => $locked,
            'matches' => count($this->qsosForCallsign($callsign, $qso)),
            'confirm' => [
                'state' => $send === null ? 'none' : ($failed ? 'failed' : ($confirmed ? 'confirmed' : 'open')),
                'date' => $confirmed ? self::stamp((string) ($send['confirmed_at'] ?? '')) : '',
                'can_open' => $confirmed,
                'can_set' => $send !== null && !$failed && !$confirmed,
            ],
            'upload' => [
                'state' => $send === null ? 'none' : ($uploaded ? 'present' : ((self::sendIsTnx($send) && ($confirmed || $status === Store::STATUS_SENT)) ? 'none' : ($send !== null && !$failed ? 'missing' : 'none'))),
                'date' => $uploaded ? self::stamp((string) ($send['uploaded_at'] ?? '')) : '',
                'url' => $uploaded ? $this->localUrl('/uploads/' . rawurlencode((string) $send['token'])) : '',
                'can_clear' => $uploaded,
            ],
            'send' => [
                'state' => $send === null ? 'none' : ($failed ? 'failed' : 'sent'),
                'date' => $send !== null && !$failed ? self::stamp((string) ($send['sent_at'] ?? '')) : '',
                'can_reset' => $send !== null && !$failed,
            ],
            'labels' => [
                'confirm' => I18n::t('overview.col_confirm'),
                'upload' => I18n::t('overview.col_upload'),
                'send' => I18n::t('popup.send'),
                'confirmed' => I18n::t('overview.confirmed'),
                'open' => I18n::t('overview.open'),
                'failed' => I18n::t('overview.failed'),
                'upload_present' => I18n::t('overview.view_card'),
                'upload_missing' => I18n::t('overview.no_upload'),
                'sent' => I18n::t('popup.sent'),
                'confirm_open' => I18n::t('popup.confirm_open'),
                'confirm_set' => I18n::t('popup.confirm_set'),
                'upload_clear' => I18n::t('popup.upload_clear'),
                'send_reset' => I18n::t('popup.send_reset'),
            ],
        ];
    }

    /**
     * @return array{qso: array<string, mixed>, send: ?array<string, mixed>, station_id: int}
     */
    private function callsignContext(int $qsoId, int $stationId, string $token, int $requestId): array
    {
        $send = null;
        $qso = [];
        if ($token !== '') {
            $send = $this->store->getOwnByToken($token);
            if ($send === null) {
                throw new \RuntimeException(I18n::t('popup.missing'));
            }
            $qsoId = (int) $send['qso_id'];
            $stationId = $stationId > 0 ? $stationId : (int) $send['station_id'];
            $decoded = json_decode((string) ($send['qso_json'] ?? ''), true);
            $qso = is_array($decoded) ? $decoded : [];
        }
        if ($requestId > 0) {
            $request = $this->store->qslRequest($requestId);
            if ($request === null) {
                throw new \RuntimeException(I18n::t('popup.missing'));
            }
            $qsoId = (int) $request['qso_id'];
            $stationId = $stationId > 0 ? $stationId : (int) $request['station_id'];
            if ($qso === [] && is_array($request['qso'] ?? null)) {
                $qso = $request['qso'];
            }
        }
        if ($qsoId > 0) {
            try {
                $live = $this->requireWavelog()->getQso($qsoId);
                if ($live !== []) {
                    $qso = $live;
                }
            } catch (\Throwable) {
                if ($qso === []) {
                    $qso = $this->storedQsoFor($qsoId);
                }
            }
        }
        if ($qso === [] || (int) ($qso['id'] ?? 0) < 1) {
            throw new \RuntimeException(I18n::t('popup.missing'));
        }
        if ($send === null) {
            $send = $this->store->latestByQso((int) $qso['id']);
        }
        if ($stationId < 1) {
            $stationId = (int) ($qso['station_id'] ?? 0);
        }
        return ['qso' => $qso, 'send' => $send, 'station_id' => $stationId];
    }

    /**
     * @param array<string, mixed> $fallback
     * @return list<array<string, mixed>>
     */
    private function qsosForCallsign(string $callsign, array $fallback): array
    {
        $callsign = Store::callsignKey($callsign);
        $found = [];
        try {
            $client = $this->requireWavelog();
            foreach ($client->listStations() as $station) {
                foreach ($client->listQsos((int) ($station['id'] ?? 0)) as $qso) {
                    if (Store::callsignKey((string) ($qso['call'] ?? '')) === $callsign) {
                        $found[(int) $qso['id']] = $qso;
                    }
                }
            }
        } catch (\Throwable) {
            $found = [];
        }
        if ($found === [] && (int) ($fallback['id'] ?? 0) > 0) {
            $found[(int) $fallback['id']] = $fallback;
        }
        return array_values($found);
    }

    /** @param array<string, mixed> $qso @param array{first_name:string,last_name:string} $contact */
    private function ownerRows(array $qso, array $contact, ?string $email, ?string $source): array
    {
        $rows = [];
        $first = $contact['first_name'] !== '' ? $contact['first_name'] : Mapping::text($qso['first_name'] ?? ($qso['fname'] ?? ''));
        $last = $contact['last_name'] !== '' ? $contact['last_name'] : Mapping::text($qso['last_name'] ?? '');
        $name = Mapping::text($qso['name'] ?? '');
        $this->pushRow($rows, I18n::t('popup.owner_name'), trim($first . ' ' . $last) !== '' ? trim($first . ' ' . $last) : $name);
        if ($name !== '' && strcasecmp($name, trim($first . ' ' . $last)) !== 0) {
            $this->pushRow($rows, I18n::t('popup.owner_full'), $name);
        }
        $this->pushRow($rows, I18n::t('popup.owner_qth'), Mapping::text($qso['qth'] ?? ''));
        $this->pushRow($rows, I18n::t('popup.owner_grid'), strtoupper(Mapping::text($qso['gridsquare'] ?? '')));
        $this->pushRow($rows, I18n::t('popup.owner_country'), Mapping::text($qso['country'] ?? ''));
        $this->pushRow($rows, I18n::t('popup.owner_state'), Mapping::text($qso['state'] ?? ''));
        $via = Mapping::text($qso['qsl_via'] ?? '');
        $this->pushRow($rows, I18n::t('popup.owner_via'), $via);
        if ($email !== null) {
            $sourceLabel = $source !== null && $source !== '' ? I18n::t('popup.source_' . $source) : '';
            $this->pushRow($rows, I18n::t('popup.owner_email'), $sourceLabel !== '' ? ($email . ' · ' . $sourceLabel) : $email);
        }
        return $rows;
    }

    /**
     * @param array<string, mixed> $qso
     * @return array{core:list<array{label:string,value:string}>,after:list<array{label:string,value:string}>}
     */
    private function qsoRows(array $qso): array
    {
        $core = [];
        $after = [];
        $this->pushRow($core, I18n::t('popup.qso_id'), (string) (int) ($qso['id'] ?? 0));
        $this->pushRow($core, I18n::t('popup.qso_call'), Store::callsignKey((string) ($qso['call'] ?? '')));
        [$date, $time] = Mapping::parseQsoDatetime($qso['qso_date'] ?? '');
        $this->pushRow($core, I18n::t('popup.qso_date'), $date);
        $this->pushRow($core, I18n::t('popup.qso_time'), $time !== '' ? $time . ' UTC' : '');
        $this->pushRow($core, I18n::t('popup.qso_band'), Mapping::text($qso['band'] ?? ''));
        $this->pushRow($core, I18n::t('popup.qso_freq'), Mapping::formatBandMhz($qso['freq'] ?? '', $qso['band'] ?? ''));
        $mode = Mapping::text($qso['submode'] ?? '') ?: Mapping::text($qso['mode'] ?? '');
        $this->pushRow($core, I18n::t('popup.qso_mode'), strtoupper($mode));
        $this->pushRow($core, I18n::t('popup.qso_rst_sent'), Mapping::text($qso['rst_sent'] ?? ''));
        $this->pushRow($core, I18n::t('popup.qso_rst_rcvd'), Mapping::text($qso['rst_rcvd'] ?? ''));
        $this->pushRow($after, I18n::t('popup.qso_sent'), Mapping::text($qso['qsl_sent'] ?? ''));
        $this->pushRow($after, I18n::t('popup.qso_rcvd'), Mapping::text($qso['qsl_rcvd'] ?? ''));
        $seen = array_fill_keys(array_merge(self::OWNER_QSO_KEYS, self::QSO_SKIP_KEYS, [
            'qso_date', 'band', 'freq', 'mode', 'submode', 'rst_sent', 'rst_rcvd', 'qsl_sent', 'qsl_rcvd',
        ]), true);
        foreach ($qso as $key => $value) {
            if (!is_string($key) || isset($seen[$key]) || is_array($value) || is_object($value)) {
                continue;
            }
            $text = trim((string) $value);
            if ($text === '') {
                continue;
            }
            $this->pushRow($after, $this->qslFieldLabel($key), $text);
        }
        return ['core' => $core, 'after' => $after];
    }

    private function qslFieldLabel(string $key): string
    {
        $message = 'popup.qsl.' . $key;
        $label = I18n::t($message);
        return $label === $message ? $key : $label;
    }

    /** @param list<array{label:string,value:string}> $rows */
    private function pushRow(array &$rows, string $label, string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            return;
        }
        $rows[] = ['label' => $label, 'value' => $value];
    }

    /** @param array<string, string> $fields */
    private function patchWavelogIfPossible(int $qsoId, array $fields): void
    {
        if ($qsoId < 1 || $this->wavelog === null) {
            return;
        }
        $this->wavelog->patchQso($qsoId, $fields);
    }

    private static function stamp(string $iso): string
    {
        $iso = trim($iso);
        if ($iso === '') {
            return '';
        }
        $time = strtotime($iso);
        return $time === false ? $iso : gmdate('Y-m-d H:i', $time) . ' UTC';
    }

    /** @param array<string, mixed> $payload */
    private function jsonResponse(array $payload, int $status = 200): Response
    {
        return Response::bytes(
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'application/json; charset=UTF-8',
            $status,
        );
    }
}
