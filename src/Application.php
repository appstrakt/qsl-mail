<?php
declare(strict_types=1);

namespace QslMail;

final class Application
{
    use RequestFlow;
    use BackupFlow;
    use CallsignDesk;

    private const SETTING_HIDE_ELECTRONIC = 'hide_electronic_confirmed';
    private const SETTING_HIDE_PAPER_SENT = 'hide_paper_sent';
    private const SETTING_HIDE_WAVELOG_UPLOADED = 'hide_wavelog_uploaded';
    private const SETTING_OPERATOR_PER_PAGE = 'operator_per_page';
    private const SETTING_OPERATOR_CALLSIGN = 'operator_callsign_search';
    private const CALLSIGN_SEARCH_MAX = 8;
    private const SETTING_RECEIVED_PER_PAGE = 'received_cards_per_page';
    private const SETTING_PROTOCOL_PER_PAGE = 'protocol_per_page';
    private const SETTING_SELECTED_TEMPLATE = 'selected_mail_template_id';
    public const SETTING_INBOX_ENABLED = 'inbox_enabled';
    /** Administrator account: "0" stops QSO sync for this account. Missing or any other value keeps sync on. */
    public const SETTING_WAVELOG_SYNC = 'wavelog_sync';
    /** Public self-registration. Missing means off: the previous code had no public registration. */
    public const SETTING_REGISTRATION_ENABLED = 'registration_enabled';
    /** Choice key of the standard card generated from the Wavelog station profile. */
    public const STANDARD_DESIGN_KEY = 'station';
    public const ALLOWED_PAGE_SIZES = [10, 20, 50, 100];
    public const DEFAULT_PAGE_SIZE = 20;

    public Store $store;
    public string $basePath = '';
    public string $assetBase = '';
    /** Null in auth mode "off": operator pages stay open as before. */
    public ?Auth $auth = null;
    private ?AuthSession $session = null;
    private bool $idleLogout = false;
    /** @var array<string,string> */
    private array $requestHeaders = [];
    /** @var callable(string):(?string)|null */
    private $qrzLookup;
    /** @var callable(string):(?string)|null */
    private $hamqthLookup;
    private ?QrzClient $qrzClient = null;
    private ?HamQthClient $hamqthClient = null;
    /** @var array<string, array{email:?string,first_name:string,last_name:string}> */
    private array $qrzContacts = [];
    /** @var array<string, array{first_name:string,last_name:string,transient_error:bool}|null> */
    private array $wavelogNameLookups = [];
    private bool $callbookFailed = false;
    private bool $lookupFailed = false;
    private WavelogTheme $themeResolver;
    /** Client with the token from config.toml: mode "off", the legacy account and checks of other tokens. */
    private ?WavelogApi $appWavelog;
    private bool $appTokenConfigured;
    /** Client of the account handling the current request; null until an account with a usable token is active. */
    private ?WavelogApi $wavelog = null;
    /** Why $wavelog is null for the active account: missing, invalid, undecryptable or unconfigured. */
    private string $tokenProblem = 'unconfigured';
    /** @var array<string,mixed>|null */
    private ?array $account = null;
    /** @var \Closure(string):(?WavelogApi) */
    private \Closure $wavelogFactory;
    private ?TokenVault $vault = null;
    private bool $languageExplicit = false;
    private string $languageCode = I18n::FALLBACK;
    private ?string $cookieConsent = null;
    private string $consentReturn = '/';

    public function __construct(
        public Config $config,
        ?WavelogApi $wavelog = null,
        public ?Mailer $mailer = null,
        ?callable $qrzLookup = null,
        ?callable $hamqthLookup = null,
        ?Store $store = null,
        private float $callbookBudgetSeconds = 3.0,
        ?WavelogTheme $themeResolver = null,
        ?callable $wavelogFactory = null,
    ) {
        $this->store = $store ?? new Store($config->dataDir, $config->cardsDir);
        $this->store->migrateDesignLibrary($config->defaultDesign);
        $this->store->syncSharedCards();
        $this->themeResolver = $themeResolver ?? new WavelogTheme($this->store, $config->wavelogUrl);
        $this->appTokenConfigured = $wavelog !== null || $config->wavelogConfigured();
        if ($wavelog === null && $config->wavelogUrl !== '') {
            $wavelog = new WavelogClient($config->wavelogUrl, $config->wavelogToken);
        }
        $this->appWavelog = $wavelog;
        $this->wavelogFactory = $wavelogFactory !== null
            ? \Closure::fromCallable($wavelogFactory)
            : static fn(string $token): ?WavelogApi => $config->wavelogUrl !== '' ? new WavelogClient($config->wavelogUrl, $token) : null;
        if ($config->authMode !== Auth::MODE_OFF) {
            $directory = $config->authMode === Auth::MODE_WAVELOG && $this->appWavelog !== null
                ? new WavelogUserDirectory($this->store, $this->appWavelog, $this->appTokenConfigured)
                : null;
            $localAlso = $directory instanceof WavelogUserDirectory ? new LocalUserDirectory($this->store) : null;
            $this->auth = new Auth($this->store, $config->authMode, null, $directory, $config->minPasswordLength, $localAlso, $config->idleTimeoutMinutes);
        }
        if ($this->mailer === null) {
            $this->mailer = new SmtpMailer($config);
        }
        if ($qrzLookup === null && $config->qrzConfigured()) {
            $this->qrzClient = new QrzClient($config->qrzUsername, $config->qrzPassword);
            $qrzLookup = function (string $callsign): ?string {
                $contact = $this->qrzClient?->lookupContact($callsign);
                if ($contact !== null) {
                    $this->qrzContacts[strtoupper(trim($callsign))] = $contact;
                }
                return $contact['email'] ?? null;
            };
        }
        if ($hamqthLookup === null && $config->hamqthConfigured()) {
            $this->hamqthClient = new HamQthClient($config->hamqthUsername, $config->hamqthPassword);
            $hamqthLookup = [$this->hamqthClient, 'lookupEmail'];
        }
        $this->qrzLookup = $this->safeLookup($qrzLookup);
        $this->hamqthLookup = $this->safeLookup($hamqthLookup);
    }

    public function handle(
        string $method,
        string $path,
        array $query = [],
        array $post = [],
        array $files = [],
        ?string $acceptLanguage = null,
        array $cookies = [],
        array $headers = [],
    ): Response {
        $method = strtoupper($method);
        $path = self::normalizePath($path);
        $this->session = null;
        $this->idleLogout = false;
        $this->requestHeaders = self::normalizeRequestHeaders($headers);
        $this->prepareLanguage($path, $query, $acceptLanguage, $cookies);
        $this->cookieConsent = I18n::consentChoice(isset($cookies[I18n::CONSENT_COOKIE]) && is_string($cookies[I18n::CONSENT_COOKIE]) ? $cookies[I18n::CONSENT_COOKIE] : null);
        $this->consentReturn = $path;
        if ($this->auth === null) {
            $this->activateAccount(Store::LEGACY_ACCOUNT_ID, true);
            return $this->finishLanguage($this->route($method, $path, $query, $post, $files, $acceptLanguage), $path);
        }
        $this->deactivateAccount();
        if (self::isPublicRoute($method, $path)) {
            if ($path === '/cookies') {
                $this->activateAccount(Store::GLOBAL_ACCOUNT_ID);
            }
            return $this->finishLanguage($this->route($method, $path, $query, $post, $files, $acceptLanguage), $path);
        }
        $response = $this->authGate($method, $path, $query, $post, $cookies)
            ?? $this->route($method, $path, $query, $post, $files, $acceptLanguage);
        $response->headers['Cache-Control'] = 'no-store';
        $response->headers['X-Frame-Options'] = 'DENY';
        $response->headers['Referrer-Policy'] = 'same-origin';
        return $this->finishLanguage($response, $path);
    }

    /** Pages for QSL recipients: reachable only with the random token from their e-mail, never behind a login. */
    public static function isPublicRoute(string $method, string $path): bool
    {
        if (preg_match('#^/bestaetigen/([^/]+)(/karte)?$#', $path, $match)) {
            if ($match[1] === 'vorschau') {
                return false;
            }
            return $method === 'GET' || ($method === 'POST' && !isset($match[2]));
        }
        if ($path === '/cookies' || self::isRequestPath($path)) {
            return $method === 'GET' || $method === 'POST';
        }
        if ($method !== 'GET') {
            return false;
        }
        return preg_match('#^/uploads/[^/]+$#', $path) === 1
            || $path === '/logo'
            || $path === '/app-logo'
            || $path === '/favicon.ico'
            || $path === '/static/app.css'
            || $path === '/static/teaser-karten.webp'
            || $path === '/static/mail-editor.js'
            || $path === '/static/callsign-popup.js'
            || preg_match('#^/static/flags/[a-z0-9-]{2,8}\.svg$#', $path) === 1
            || preg_match('#^/static/fonts/JetBrainsMono-(?:Regular|Bold)\.ttf$#', $path) === 1;
    }

    private function route(
        string $method,
        string $path,
        array $query,
        array $post,
        array $files,
        ?string $acceptLanguage,
    ): Response {
        $effectiveAcceptLanguage = ConfirmI18n::readAcceptLanguage($acceptLanguage);

        if (($method === 'GET' || $method === 'POST') && self::isRequestPath($path)) {
            return $this->handleRequestRoute($method, $path, $query, $post, $files, $effectiveAcceptLanguage);
        }

        try {
            if (self::isBackupPath($path)) {
                $response = $this->handleBackupRoute($method, $path, $query, $post, $files);
                if ($response !== null) {
                    return $response;
                }
            }
            if ($method === 'GET' && $path === '/anfragen') {
                return $this->requestsPage($query);
            }
            if ($method === 'GET' && preg_match('#^/anfragen/(\d+)/karte$#', $path, $match)) {
                return $this->requestUpload((int) $match[1]);
            }
            if ($method === 'POST' && preg_match('#^/anfragen/(automatik|system|teaser|senden|ablehnen)$#', $path, $match)) {
                return $this->requestsAction($match[1], $post);
            }
            if ($method === 'GET' && $path === '/') {
                return $this->operator($query);
            }
            if ($method === 'GET' && $path === '/kartendesign') {
                return $this->cardDesignPage($query);
            }
            if ($method === 'GET' && $path === '/kartendesign/bild') {
                return $this->showDesignImage($query);
            }
            if ($method === 'POST' && $path === '/kartendesign/hochladen') {
                return $this->uploadDesign($post, $files);
            }
            if ($method === 'POST' && ($path === '/kartendesign/umbenennen' || $path === '/kartendesign/entfernen')) {
                return $this->changeDesign($path === '/kartendesign/entfernen', $post);
            }
            if ($method === 'POST' && $path === '/kartendesign/kopie-loeschen') {
                return $this->deleteLayoutCopy($post);
            }
            if ($method === 'POST' && $path === '/kartendesign/vorgabe') {
                return $this->chooseDefaultDesign($post);
            }
            if ($method === 'GET' && $path === '/kartendesigner') {
                return $this->cardDesignerPage($query);
            }
            if ($method === 'GET' && $path === '/kartendesigner/karte') {
                return $this->cardDesignerPreview($query);
            }
            if ($method === 'POST' && $path === '/kartendesigner/speichern') {
                return $this->saveCardLayout($post);
            }
            if ($method === 'POST' && $path === '/kartendesigner/zuruecksetzen') {
                return $this->clearCardLayout($post);
            }
            if ($method === 'GET' && $path === '/kartendesigner/logo') {
                return $this->showCardLogo($query);
            }
            if ($method === 'POST' && $path === '/kartendesigner/logo') {
                return $this->uploadCardLogo($post, $files);
            }
            if ($method === 'GET' && preg_match('#^/design/(\d+)$#', $path, $match)) {
                return $this->showDesign((int) $match[1]);
            }
            if ($method === 'GET' && preg_match('#^/vorschau/(\d+)$#', $path, $match)) {
                return $this->previewPage((int) $match[1], (int) ($query['station_id'] ?? 0), self::designKey($query['design'] ?? null));
            }
            if ($method === 'GET' && preg_match('#^/vorschau/(\d+)/karte$#', $path, $match)) {
                return $this->previewCard((int) $match[1], (int) ($query['station_id'] ?? 0), self::designKey($query['design'] ?? null));
            }
            if ($method === 'POST' && $path === '/kartenfelder') {
                return $this->saveCardOptions($post);
            }
            if ($method === 'GET' && $path === '/vorlagen') {
                return $this->mailTemplatesPage($query);
            }
            if ($method === 'GET' && $path === '/vorlagen/export') {
                return $this->exportMailTexts();
            }
            if ($method === 'POST' && $path === '/vorlagen/speichern') {
                return $this->saveMailTemplate($post);
            }
            if ($method === 'POST' && $path === '/vorlagen/dank') {
                return $this->saveThanksMail($post);
            }
            if ($method === 'POST' && $path === '/vorlagen/import') {
                return $this->importMailTexts($post, $files);
            }
            if ($method === 'POST' && $path === '/vorlagen/loeschen') {
                return $this->deleteMailTemplate($post);
            }
            if ($method === 'GET' && $path === '/erhaltene-karten') {
                return $this->receivedCardsPage($query);
            }
            if ($method === 'POST' && $path === '/erhaltene-karten/status') {
                return $this->updateReceivedCardStatus($post);
            }
            if ($method === 'POST' && $path === '/erhaltene-karten/aktion') {
                return $this->receivedCardsBulkAction($post);
            }
            if ($method === 'GET' && $path === '/qso-info') {
                return $this->callsignInfo($query);
            }
            if ($method === 'POST' && $path === '/qso-info/status') {
                return $this->callsignStatus($post);
            }
            if ($method === 'POST' && $path === '/qso-info/email') {
                return $this->callsignEmail($post);
            }
            if ($method === 'POST' && $path === '/qso-info/sperre') {
                return $this->callsignLockAction($post);
            }
            if ($method === 'GET' && $path === '/posteingang') {
                return $this->inboxAdminPage($query);
            }
            if ($method === 'POST' && $path === '/posteingang') {
                return $this->switchInbox($post);
            }
            if ($method === 'GET' && $path === '/benachrichtigung') {
                return $this->noticeTextsPage($query);
            }
            if ($method === 'GET' && $path === '/hinweistexte') {
                $kept = array_filter(array_intersect_key($query, ['station_id' => 1, 'lang' => 1]), 'is_string');
                return Response::redirect($this->localUrl('/benachrichtigung' . ($kept !== [] ? '?' . http_build_query($kept) : '')));
            }
            if ($method === 'POST' && ($path === '/benachrichtigung' || $path === '/hinweistexte')) {
                return $this->saveNoticeTexts($post);
            }
            if ($method === 'GET' && $path === '/protokoll') {
                return $this->protocolPage($query);
            }
            if ($method === 'GET' && $path === '/handbuch') {
                return $this->handbookPage($query);
            }
            if ($path === '/cookies' && $method === 'GET') {
                return $this->cookiesPage($query);
            }
            if ($path === '/cookies' && $method === 'POST') {
                return $this->saveCookieChoice($post);
            }
            if ($method === 'POST' && $path === '/senden') {
                return $this->sendCards($post);
            }
            if ($method === 'GET' && $path === '/bestaetigen/vorschau') {
                return $this->confirmPreviewPage($query, $post, false, $effectiveAcceptLanguage);
            }
            if ($method === 'GET' && $path === '/bestaetigen/vorschau/karte') {
                return $this->confirmPreviewCard($query);
            }
            if ($method === 'POST' && $path === '/bestaetigen/vorschau') {
                return $this->confirmPreviewPage($query, $post, true, $effectiveAcceptLanguage);
            }
            if ($method === 'GET' && preg_match('#^/bestaetigen/([^/]+)$#', $path, $match)) {
                return $this->confirmPage($match[1], $query, $effectiveAcceptLanguage);
            }
            if ($method === 'GET' && preg_match('#^/bestaetigen/([^/]+)/karte$#', $path, $match)) {
                return $this->confirmCard($match[1]);
            }
            if ($method === 'POST' && preg_match('#^/bestaetigen/([^/]+)$#', $path, $match)) {
                return $this->confirmReceipt($match[1], $query, $post, $files, $effectiveAcceptLanguage);
            }
            if ($method === 'GET' && preg_match('#^/uploads/([^/]+)$#', $path, $match)) {
                return $this->showUpload($match[1], self::toBool($query['download'] ?? false));
            }
            if ($method === 'GET' && $path === '/logo') {
                return $this->showLogo('Appstrakt-Logo-trans.png');
            }
            if ($method === 'GET' && $path === '/app-logo') {
                return $this->showLogo('QSL-Mail.png');
            }
            if ($method === 'GET' && $path === '/favicon.ico') {
                return $this->showLogo('favicon.ico', 'image/x-icon');
            }
            if ($method === 'GET' && $path === '/static/teaser-karten.webp') {
                return new Response(200, (string) file_get_contents(QSLMAIL_ROOT . '/public/static/teaser-karten.webp'), [
                    'Content-Type' => 'image/webp',
                    'Cache-Control' => 'public, max-age=86400',
                ]);
            }
            if ($method === 'GET' && $path === '/static/app.css') {
                $css = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/app.css');
                return Response::bytes($css, 'text/css; charset=UTF-8');
            }
            if ($method === 'GET' && preg_match('#^/static/flags/([a-z0-9-]{2,8})\.svg$#', $path, $match)) {
                return $this->showFlag($match[1]);
            }
            if ($method === 'GET' && $path === '/static/kartendesigner.js') {
                $js = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/kartendesigner.js');
                return Response::bytes($js, 'text/javascript; charset=UTF-8');
            }
            if ($method === 'GET' && $path === '/static/mail-editor.js') {
                $js = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/mail-editor.js');
                return Response::bytes($js, 'text/javascript; charset=UTF-8');
            }
            if ($method === 'GET' && $path === '/static/callsign-popup.js') {
                $js = (string) file_get_contents(QSLMAIL_ROOT . '/public/static/callsign-popup.js');
                return Response::bytes($js, 'text/javascript; charset=UTF-8');
            }
            if ($method === 'GET' && preg_match('#^/static/fonts/((?:DejaVu(?:Sans|Serif|SansMono)(?:-Bold)?|JetBrainsMono-(?:Regular|Bold))\.ttf)$#', $path, $match)) {
                return $this->showFont($match[1]);
            }
        } catch (WavelogError $exc) {
            if ($this->adminSyncDisabled()) {
                return $this->adminStatsOverview($query);
            }
            return Response::html($this->render('operator', [
                'stations' => [],
                'station' => null,
                'rows' => [],
                'error' => $this->pageWavelogError($exc),
                'notice' => null,
                'hide_paper_sent' => false,
                'hidden_paper_sent_count' => 0,
                'hide_electronic' => false,
                'hidden_electronic_count' => 0,
                'callsign_search' => '',
                'page' => 1,
                'per_page' => self::DEFAULT_PAGE_SIZE,
                'total_items' => 0,
                'total_pages' => 1,
                'page_start' => 0,
                'page_end' => 0,
                'allowed_page_sizes' => self::ALLOWED_PAGE_SIZES,
                'pse_template' => $this->store->sendMailTemplate(MailTemplates::KIND_PSE),
                'tnx_template' => $this->store->sendMailTemplate(MailTemplates::KIND_TNX),
            ]), 200);
        }

        return Response::html(I18n::t('error.not_found'), 404);
    }

    private static function isConfirmPath(string $path): bool
    {
        return $path === '/bestaetigen' || str_starts_with($path, '/bestaetigen/') || self::isRequestPath($path);
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $cookies */
    private function prepareLanguage(string $path, array $query, ?string $acceptLanguage, array $cookies): void
    {
        I18n::boot($this->config->language);
        $this->languageExplicit = false;
        $this->languageCode = I18n::installation();
        if (self::isConfirmPath($path)) {
            return;
        }
        $requested = isset($query['lang']) ? (string) $query['lang'] : null;
        $cookie = isset($cookies[I18n::COOKIE]) && is_string($cookies[I18n::COOKIE]) ? $cookies[I18n::COOKIE] : null;
        [$code, $explicit] = I18n::resolve($requested, $cookie, $acceptLanguage);
        I18n::use($code);
        $this->languageCode = $code;
        $this->languageExplicit = $explicit;
    }

    private function finishLanguage(Response $response, string $path): Response
    {
        if ($this->languageExplicit && $this->cookieConsent === I18n::CONSENT_ALL && !self::isConfirmPath($path)) {
            $response->withCookie(I18n::cookieHeader($this->languageCode, $this->cookiePath()));
        }
        return $response;
    }

    private function cookiesPage(array $query): Response
    {
        return Response::html($this->render('cookies', [
            'station_id' => (int) ($query['station_id'] ?? 0),
        ]));
    }

    private function saveCookieChoice(array $post): Response
    {
        $choice = (string) ($post['wahl'] ?? '');
        if (I18n::consentChoice($choice) === null) {
            return Response::redirect($this->basePath . '/cookies');
        }
        $this->cookieConsent = $choice;
        $target = self::safeReturnPath((string) ($post['weiter'] ?? '/cookies'));
        $response = Response::redirect($this->basePath . $target)
            ->withCookie(I18n::consentHeader($choice, $this->cookiePath()));
        if ($choice === I18n::CONSENT_ALL) {
            $response->withCookie(I18n::cookieHeader($this->languageCode, $this->cookiePath()));
        } else {
            $response->withCookie(I18n::forgetLanguageHeader($this->cookiePath()));
        }
        return $response;
    }

    private function useConfirmHelpLanguage(string $lang): void
    {
        I18n::use(I18n::has($lang) ? $lang : 'en');
    }

    /** @return list<array{token:string,label:string,group:string,description:string}> */
    private static function translatedVariables(): array
    {
        $groups = [
            'Kontakt' => 'var.group.contact',
            'QSO' => 'var.group.qso',
            'QSL & Station' => 'var.group.qsl',
            'Karte & Link' => 'var.group.card',
        ];
        $out = [];
        foreach (MailTemplates::variableDefinitions() as $item) {
            $name = trim($item['token'], '{}');
            $out[] = [
                'token' => $item['token'],
                'label' => I18n::t('var.' . $name),
                'group' => I18n::t($groups[$item['group']] ?? 'var.group.qso'),
                'description' => I18n::t('var.desc.' . $name),
            ];
        }
        return $out;
    }

    /** @return array<string, string> */
    private static function fieldLabels(): array
    {
        $labels = [];
        foreach (array_keys(CardLayout::FIELDS) as $field) {
            $labels[$field] = I18n::t('field.' . $field);
        }
        return $labels;
    }

    /** @return array<string, string> */
    private static function fontLabels(): array
    {
        $labels = [];
        foreach (array_keys(CardLayout::FONTS) as $font) {
            $labels[$font] = I18n::t('font.' . $font);
        }
        return $labels;
    }

    public static function fromGlobals(): self
    {
        return new self(Config::load());
    }

    public function handleGlobals(): Response
    {
        $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        [$this->basePath, $this->assetBase] = self::detectBases(
            $requestPath,
            isset($_SERVER['DOCUMENT_ROOT']) ? (string) $_SERVER['DOCUMENT_ROOT'] : null,
            QSLMAIL_ROOT,
            (string) ($_SERVER['SCRIPT_NAME'] ?? ''),
        );
        $path = self::stripBase($requestPath, $this->basePath);
        $acceptLanguage = ConfirmI18n::readAcceptLanguage();
        $this->clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $this->crossSite = in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '', ['cross-site', 'same-site'], true);
        $this->postTooLarge = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
        return $this->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $_GET, $_POST, $_FILES, $acceptLanguage, $_COOKIE, self::headersFromGlobals());
    }

    /** @return array<string,string> */
    private static function headersFromGlobals(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_') && is_string($value)) {
                $headers[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = $value;
            }
        }
        return $headers;
    }

    /**
     * @param array<string,mixed> $headers
     * @return array<string,string>
     */
    private static function normalizeRequestHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $normalized[strtolower($name)] = $value;
            }
        }
        return $normalized;
    }

    /**
     * Page navigations and form posts count as activity. Browser-initiated fetches do not.
     */
    private function requestCountsAsActivity(string $method): bool
    {
        if ($method === 'POST') {
            return true;
        }
        $purpose = strtolower(($this->requestHeaders['sec-purpose'] ?? '') . ' ' . ($this->requestHeaders['purpose'] ?? '') . ' ' . ($this->requestHeaders['x-moz'] ?? ''));
        if (str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender')) {
            return false;
        }
        $dest = strtolower($this->requestHeaders['sec-fetch-dest'] ?? '');
        return !in_array($dest, ['image', 'style', 'script', 'font', 'audio', 'video', 'track', 'manifest', 'object', 'embed', 'worker', 'sharedworker', 'serviceworker', 'report'], true);
    }

    /**
     * @return array{0:string,1:string} route base and asset base, each without trailing slash
     */
    public static function detectBases(
        string $requestPath,
        ?string $documentRoot,
        string $appRoot,
        string $scriptName = '',
    ): array {
        $requestPath = self::cleanPath($requestPath);
        $publicUrl = self::urlPrefix($documentRoot, $appRoot . '/public');
        $rootUrl = self::urlPrefix($documentRoot, $appRoot);

        if ($publicUrl !== null && self::underBase($requestPath, $publicUrl)) {
            return [$publicUrl, $publicUrl];
        }
        if ($rootUrl !== null && self::underBase($requestPath, $rootUrl)) {
            $assetBase = ($rootUrl === '' ? '' : $rootUrl) . '/public';
            return [$rootUrl, $assetBase];
        }

        $scriptName = self::cleanPath($scriptName !== '' ? $scriptName : '/index.php');
        $scriptDir = str_replace('\\', '/', dirname($scriptName));
        if ($scriptDir === '/' || $scriptDir === '.' || $scriptDir === '\\') {
            $scriptDir = '';
        }
        if ($scriptDir !== '' && self::underBase($requestPath, $scriptDir)) {
            $assetBase = str_ends_with($scriptDir, '/public') ? $scriptDir : $scriptDir . '/public';
            if (str_ends_with($scriptDir, '/public')) {
                return [$scriptDir, $scriptDir];
            }
            return [$scriptDir, $assetBase];
        }
        return ['', ''];
    }

    /** Content hash for the favicon link, so browsers drop a cached older icon. */
    public static function faviconVersion(): string
    {
        static $version = null;
        if ($version === null) {
            $hash = @hash_file('sha256', QSLMAIL_ROOT . '/assets/favicon.ico');
            $version = is_string($hash) ? substr($hash, 0, 12) : '';
        }
        return $version;
    }

    /** Content hash for app.css links: Apache serves the file without Cache-Control, so browsers would otherwise keep stale CSS. */
    public static function assetVersion(): string
    {
        static $version = null;
        if ($version === null) {
            $hash = @hash_file('sha256', QSLMAIL_ROOT . '/public/static/app.css');
            $version = is_string($hash) ? substr($hash, 0, 12) : '';
        }
        return $version;
    }

    public static function stripBase(string $path, string $base): string
    {
        $path = self::cleanPath($path);
        $base = rtrim($base, '/');
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
            $path = $path === '' ? '/' : $path;
        }
        return self::normalizePath($path);
    }

    public static function normalizePath(string $path): string
    {
        $path = self::cleanPath($path);
        if ($path === '/index.php') {
            return '/';
        }
        if (str_starts_with($path, '/index.php/')) {
            $path = substr($path, strlen('/index.php'));
        }
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path === '' ? '/' : $path;
    }

    private static function cleanPath(string $path): string
    {
        $path = parse_url($path, PHP_URL_PATH) ?: $path;
        $path = '/' . trim(str_replace('\\', '/', $path), '/');
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private static function underBase(string $path, string $base): bool
    {
        if ($base === '') {
            return true;
        }
        return $path === $base || str_starts_with($path, $base . '/');
    }

    private static function urlPrefix(?string $documentRoot, string $fsPath): ?string
    {
        if ($documentRoot === null || $documentRoot === '') {
            return null;
        }
        $doc = realpath($documentRoot);
        $fs = realpath($fsPath);
        if ($doc === false || $fs === false) {
            return null;
        }
        if ($fs === $doc) {
            return '';
        }
        $prefix = rtrim($doc, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($fs, $prefix)) {
            return null;
        }
        return '/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($fs, strlen($prefix)));
    }

    private function localUrl(string $path): string
    {
        return $this->basePath . $path;
    }

    public function confirmUrl(string $token): string
    {
        return $this->config->resolvedPublicBaseUrl() . '/bestaetigen/' . rawurlencode($token);
    }

    private function operator(array $query): Response
    {
        if ($this->adminSyncDisabled()) {
            return $this->adminStatsOverview($query);
        }
        $notice = isset($query['notice']) ? (string) $query['notice'] : null;
        $error = isset($query['error']) ? (string) $query['error'] : null;
        $stationId = isset($query['station_id']) ? (int) $query['station_id'] : null;
        $hidePaperSent = $this->resolveHidePaperSentFilter($query);
        $hideElectronic = $this->resolveHideElectronicFilter($query);
        $callsignSearch = $this->resolveCallsignSearch($query);
        $perPage = $this->resolvePerPage($query, self::SETTING_OPERATOR_PER_PAGE);
        $requestedPage = (int) ($query['page'] ?? 1);
        $pseTemplate = $this->store->sendMailTemplate(MailTemplates::KIND_PSE);
        $tnxTemplate = $this->store->sendMailTemplate(MailTemplates::KIND_TNX);
        try {
            $context = $this->loadStationContext($stationId, $hideElectronic, $hidePaperSent, $requestedPage, $perPage, $callsignSearch);
        } catch (WavelogError $exc) {
            return Response::html($this->render('operator', [
                'stations' => [],
                'station' => null,
                'rows' => [],
                'error' => $this->pageWavelogError($exc),
                'notice' => $notice,
                'hide_paper_sent' => $hidePaperSent,
                'hidden_paper_sent_count' => 0,
                'hide_electronic' => $hideElectronic,
                'hidden_electronic_count' => 0,
                'callsign_search' => $callsignSearch,
                'page' => 1,
                'per_page' => $perPage,
                'total_items' => 0,
                'total_pages' => 1,
                'page_start' => 0,
                'page_end' => 0,
                'allowed_page_sizes' => self::ALLOWED_PAGE_SIZES,
                'pse_template' => $pseTemplate,
                'tnx_template' => $tnxTemplate,
            ]));
        }
        $notes = array_values(array_filter([$notice, $context['notice'] ?? null], static fn($value) => is_string($value) && $value !== ''));
        $context['notice'] = $notes === [] ? null : implode(' ', $notes);
        $context['error'] = $error ?: ($context['error'] ?? null);
        $context['pse_template'] = $pseTemplate;
        $context['tnx_template'] = $tnxTemplate;
        $currentStation = is_array($context['station'] ?? null) ? $context['station'] : null;
        $currentStationId = $currentStation !== null ? (int) $currentStation['id'] : 0;
        $context['design_choices'] = $currentStation !== null ? $this->designChoices($currentStationId, $currentStation) : [];
        $context['preselected_design'] = $currentStationId > 0 ? $this->preselectedDesignKey($currentStationId) : null;
        $context['default_design'] = $currentStationId > 0 ? $this->store->defaultDesign($currentStationId) : null;
        $context['pending_requests'] = $this->store->countPendingQslRequests();
        return Response::html($this->render('operator', $context));
    }

    private function loadStationContext(
        ?int $stationId,
        bool $hideElectronic = false,
        bool $hidePaperSent = false,
        int $requestedPage = 1,
        int $perPage = self::DEFAULT_PAGE_SIZE,
        string $callsignSearch = '',
    ): array {
        $client = $this->requireWavelog();
        $stations = $client->listStations();
        $client->ensureSupportedVersion($stations);
        $this->store->rememberStationCalls($stations);
        $stations = $this->withStationQthAll($stations);
        if ($stations === []) {
            return [
                'stations' => [],
                'station' => null,
                'rows' => [],
                'hide_paper_sent' => $hidePaperSent,
                'hidden_paper_sent_count' => 0,
                'hide_electronic' => $hideElectronic,
                'hidden_electronic_count' => 0,
                'callsign_search' => $callsignSearch,
                'page' => 1,
                'per_page' => $perPage,
                'total_items' => 0,
                'total_pages' => 1,
                'page_start' => 0,
                'page_end' => 0,
                'allowed_page_sizes' => self::ALLOWED_PAGE_SIZES,
            ];
        }
        $station = $this->selectStation($stations, $stationId, $client);
        $qsos = $client->listQsos((int) $station['id']);
        $notes = [];
        if ($client->qsoListTruncated()) {
            $notes[] = I18n::t('msg.partial_qsos');
        }
        $visibleQsos = $qsos;
        $hiddenPaperSentCount = 0;
        if ($hidePaperSent) {
            $filteredPaper = Selection::selectOpenQsos($visibleQsos);
            $hiddenPaperSentCount = count($visibleQsos) - count($filteredPaper);
            $visibleQsos = $filteredPaper;
        }
        $hiddenElectronicCount = 0;
        $errors = [];
        if ($hideElectronic && $visibleQsos !== []) {
            [$qsoSince, $qsoUntil] = self::qsoDateRange($visibleQsos);
            try {
                $confirmations = $client->listElectronicConfirmations(
                    (int) $station['id'],
                    Selection::ELECTRONIC_CONFIRMATION_TYPES,
                    $qsoSince,
                    $qsoUntil,
                );
                if ($client->confirmationListTruncated()) {
                    $notes[] = I18n::t('msg.partial_electronic');
                }
                $filtered = Selection::excludeElectronicallyConfirmed($visibleQsos, $confirmations);
                $hiddenElectronicCount = count($visibleQsos) - count($filtered);
                $visibleQsos = $filtered;
            } catch (WavelogError $exc) {
                $errors[] = I18n::t('msg.electronic_failed', self::shownWavelog($exc));
            }
        }
        $beforeCallsignSearch = count($visibleQsos);
        $visibleQsos = self::filterQsosByCallsign($visibleQsos, $callsignSearch);
        $paged = self::paginateItems($visibleQsos, $requestedPage, $perPage);
        $rows = [];
        $deadline = microtime(true) + $this->callbookBudgetSeconds;
        $pending = false;
        foreach ($paged['items'] as $qso) {
            [$email, $source, $emailPending, $emailLocked] = $this->partnerEmail($qso);
            if ($emailPending) {
                $pending = true;
            }
            $contact = $this->resolveContactNames($qso, true, $deadline, false);
            $rows[] = [
                'qso' => $qso,
                'email' => $email,
                'email_source' => $source,
                'email_pending' => $emailPending,
                'email_locked' => $emailLocked,
                'send' => $this->store->latestByQso((int) $qso['id']),
                'fields' => $this->cardFieldsFor($qso, $station, $contact),
            ];
        }
        if ($pending) {
            $notes[] = I18n::t('msg.address_pending');
        }
        return [
            'stations' => $stations,
            'station' => $station,
            'rows' => $rows,
            'notice' => $notes === [] ? null : implode(' ', $notes),
            'error' => $errors === [] ? null : implode(' ', $errors),
            'hide_paper_sent' => $hidePaperSent,
            'hidden_paper_sent_count' => $hiddenPaperSentCount,
            'hide_electronic' => $hideElectronic,
            'hidden_electronic_count' => $hiddenElectronicCount,
            'callsign_search' => $callsignSearch,
            'callsign_search_miss' => $callsignSearch !== '' && $beforeCallsignSearch > 0 && $visibleQsos === [],
            'page' => $paged['page'],
            'per_page' => $paged['per_page'],
            'total_items' => $paged['total_items'],
            'total_pages' => $paged['total_pages'],
            'page_start' => $paged['start_item'],
            'page_end' => $paged['end_item'],
            'allowed_page_sizes' => self::ALLOWED_PAGE_SIZES,
        ];
    }

    /** @param list<array<string, mixed>> $stations */
    private function selectStation(array $stations, ?int $stationId, WavelogApi $client): array
    {
        if ($stationId === null || $stationId === 0) {
            $active = $stations[0];
            foreach ($stations as $item) {
                if (!empty($item['active'])) {
                    $active = $item;
                    break;
                }
            }
            $stationId = (int) $active['id'];
        }
        foreach ($stations as $item) {
            if ((int) $item['id'] === $stationId) {
                return $item;
            }
        }
        return $this->withStationQth($client->getStation($stationId), $stationId);
    }

    private function cardDesignPage(array $query): Response
    {
        $notice = isset($query['notice']) ? (string) $query['notice'] : null;
        $error = $this->shownPageError(isset($query['error']) ? (string) $query['error'] : null);
        $stationId = isset($query['station_id']) ? (int) $query['station_id'] : null;
        $stations = [];
        $station = null;
        $loadError = null;
        try {
            $client = $this->requireWavelog();
            $stations = $client->listStations();
            $client->ensureSupportedVersion($stations);
            $stations = $this->withStationQthAll($stations);
            $station = $stations !== [] ? $this->selectStation($stations, $stationId, $client) : null;
        } catch (WavelogError $exc) {
            $stations = [];
            $loadError = $this->pageWavelogError($exc);
        }
        $currentStationId = $station !== null ? (int) $station['id'] : 0;
        return Response::html($this->render('card_design', [
            'stations' => $stations,
            'station' => $station,
            'designs' => $this->designChoices($currentStationId, $station),
            'preselected_design' => $currentStationId > 0 ? $this->preselectedDesignKey($currentStationId) : null,
            'default_design' => $currentStationId > 0 ? $this->store->defaultDesign($currentStationId) : null,
            'is_admin' => $this->isAdmin(),
            'token_missing' => $loadError !== null && $this->tokenProblem !== 'unconfigured' && $this->wavelog === null,
            'notice' => $notice,
            'error' => $loadError ?? $error,
        ]));
    }

    private function uploadDesign(array $post, array $files): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        $scope = (string) ($post['scope'] ?? '') === Store::DESIGN_BLANK ? Store::DESIGN_BLANK : Store::DESIGN_OWN;
        if ($scope === Store::DESIGN_BLANK && !$this->isAdmin()) {
            return $this->accessDenied(I18n::t('msg.blank_upload_admin'), 403);
        }
        $file = $files['design'] ?? null;
        try {
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new \InvalidArgumentException(I18n::t('msg.choose_image'));
            }
            $content = (string) file_get_contents((string) $file['tmp_name']);
            $this->validateUpload(isset($file['type']) ? (string) $file['type'] : null, $content);
            $png = Cards::normalizeDesignUpload($content);
            $name = trim((string) ($post['name'] ?? ''));
            if ($name === '') {
                $name = pathinfo((string) ($file['name'] ?? ''), PATHINFO_FILENAME) ?: I18n::t('design.unnamed');
            }
            $designId = $this->store->addDesign($scope, $name, $png);
        } catch (\Throwable $exc) {
            return $this->designPageRedirect($stationId, 'error', I18n::t('msg.design_save_failed', self::userFacingError($exc)));
        }
        $saved = (string) ($this->store->getDesign($designId)['name'] ?? $name);
        return $this->designPageRedirect($stationId, 'notice', $scope === Store::DESIGN_BLANK
            ? I18n::t('msg.blank_saved', $saved)
            : I18n::t('msg.own_saved', $saved));
    }

    private function changeDesign(bool $remove, array $post): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        $designId = (int) ($post['design_id'] ?? 0);
        $design = $this->store->visibleDesign($designId);
        if ($design === null) {
            return $this->designPageRedirect($stationId, 'error', I18n::t('msg.not_found_design'));
        }
        if ($design['scope'] === Store::DESIGN_BLANK && !$this->isAdmin()) {
            return $this->accessDenied(I18n::t('msg.blank_manage_admin'), 403);
        }
        if ($remove) {
            if ($this->store->designInActiveRun($designId)) {
                return $this->designPageRedirect($stationId, 'error', I18n::t('msg.design_busy', (string) $design['name']));
            }
            if ($design['scope'] === Store::DESIGN_BLANK) {
                $this->keepPersonalCopies($design);
            }
            $this->store->removeDesign($designId);
            return $this->designPageRedirect($stationId, 'notice', I18n::t('msg.design_removed', (string) $design['name']));
        }
        try {
            $this->store->renameDesign($designId, (string) ($post['name'] ?? ''));
        } catch (\InvalidArgumentException $exc) {
            return $this->designPageRedirect($stationId, 'error', $exc->getMessage());
        }
        $renamed = (string) ($this->store->getDesign($designId)['name'] ?? '');
        return $this->designPageRedirect($stationId, 'notice', I18n::t('msg.design_renamed', (string) $design['name'], $renamed));
    }

    /** Deletes the active account's layout copy of one standard card for one station; the card itself stays. */
    private function deleteLayoutCopy(array $post): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        $design = $this->resolveDesign(self::designKey($post['design'] ?? null), $stationId);
        if ($design === null || !$this->hasLayoutCopy($design, $stationId)) {
            return $this->designPageRedirect($stationId, 'error', I18n::t('msg.copy_missing'));
        }
        try {
            $this->dropLayoutCopy($design, $stationId);
        } catch (WavelogError $exc) {
            $shown = $this->pageWavelogError($exc);
            return $this->designPageRedirect($stationId, 'error', $shown ?? '');
        }
        return $this->designPageRedirect($stationId, 'notice', I18n::t('msg.copy_deleted', (string) $design['name']));
    }

    private function chooseDefaultDesign(array $post): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        if ($stationId <= 0) {
            return $this->designPageRedirect(0, 'error', I18n::t('msg.default_needs_station'));
        }
        $key = self::designKey($post['design'] ?? null);
        if ($key === '') {
            $this->store->clearDefaultDesign($stationId);
            if (($post['zurueck'] ?? '') === 'uebersicht') {
                return Response::redirect($this->localUrl('/?' . http_build_query(['station_id' => $stationId, 'notice' => I18n::t('msg.default_cleared')])));
            }
            return $this->designPageRedirect($stationId, 'notice', I18n::t('msg.default_cleared'));
        }
        $design = $this->resolveDesign($key, $stationId);
        if ($design === null) {
            return $this->designPageRedirect($stationId, 'error', I18n::t('msg.not_found_design'));
        }
        $this->store->setDefaultDesign($stationId, (string) $design['key'], (string) $design['name']);
        return $this->designPageRedirect($stationId, 'notice', I18n::t('msg.default_saved', (string) $design['name']));
    }

    private function designPageRedirect(int $stationId, string $key, string $message): Response
    {
        $params = $stationId > 0 ? ['station_id' => $stationId] : [];
        if ($message !== '') {
            $params[$key] = $message;
        }
        return Response::redirect($this->localUrl('/kartendesign' . ($params === [] ? '' : '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986))));
    }

    private static function userFacingError(\Throwable $exc): string
    {
        if ($exc instanceof \PDOException) {
            return I18n::t('msg.storage');
        }
        if ($exc instanceof WavelogError) {
            return self::shownWavelog($exc);
        }
        return $exc->getMessage();
    }

    private static function shownWavelog(WavelogError $exc): string
    {
        $message = $exc->getMessage();
        return $message === AccountWavelog::REVOKED_MESSAGE || $message === I18n::t('wavelog.revoked')
            ? I18n::t('wavelog.revoked')
            : $message;
    }

    private function pageWavelogError(WavelogError $exc): ?string
    {
        return $this->shownPageError(self::shownWavelog($exc));
    }

    private function shownPageError(?string $message): ?string
    {
        if ($message === null || $message === '') {
            return $message === '' ? null : $message;
        }
        if ($this->adminSyncDisabled() && $this->isMissingTokenMessage($message)) {
            return null;
        }
        return $message;
    }

    private function isMissingTokenMessage(string $message): bool
    {
        return $message === I18n::t('msg.token_missing')
            || $message === I18n::t('msg.token_missing_admin');
    }

    private function showDesign(int $stationId): Response
    {
        $path = $this->designPathFor($stationId);
        return Response::bytes(Cards::toPng((string) file_get_contents($path)), 'image/png');
    }

    /** Raw image of one selectable design; foreign own designs and removed ones are not found. */
    private function showDesignImage(array $query): Response
    {
        $stationId = (int) ($query['station_id'] ?? 0);
        $design = $this->resolveDesign(self::designKey($query['design'] ?? null), $stationId);
        if ($design === null) {
            return new Response(404, I18n::t('msg.design_missing_plain'), ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        if (($query['kopie'] ?? '') === '1' && $this->hasLayoutCopy($design, $stationId)) {
            $fields = MailTemplates::sampleFields($this->tryLoadStation($stationId));
            $png = Cards::render($design['path'], $fields, $this->layoutFor($design, $stationId));
            return new Response(200, $png, ['Content-Type' => 'image/png', 'Cache-Control' => 'no-store']);
        }
        return Response::bytes(Cards::toPng((string) file_get_contents($design['path'])), 'image/png');
    }

    private function showFont(string $file): Response
    {
        $path = QSLMAIL_ROOT . '/assets/fonts/' . $file;
        if (!is_file($path)) {
            return new Response(404, '');
        }
        return new Response(200, (string) file_get_contents($path), [
            'Content-Type' => 'font/ttf',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /** Storage key of the active account's layout: a design id, or the standard card of one station. */
    private function layoutKey(array $design, int $stationId): string
    {
        return ($design['key'] ?? '') === self::STANDARD_DESIGN_KEY
            ? 'station:' . $stationId
            : 'd:' . (string) ($design['key'] ?? '');
    }

    /** True when the active account keeps its own layout copy of a standard card instead of editing the shared one. */
    private function usesLayoutCopy(array $design): bool
    {
        return ($design['kind'] ?? '') === Store::DESIGN_BLANK && !$this->isAdmin();
    }

    /** Key of the active account's own layout for this design and station. */
    private function personalLayoutKey(array $design, int $stationId): string
    {
        $key = $this->layoutKey($design, $stationId);
        if (($design['kind'] ?? '') !== Store::DESIGN_BLANK) {
            return $key;
        }
        return $this->store->layoutCopyKey($key, $stationId)
            ?? ($stationId > 0 && $this->usesLayoutCopy($design) ? Store::stationLayoutKey($key, $stationId) : $key);
    }

    private function hasLayoutCopy(array $design, int $stationId): bool
    {
        $kind = (string) ($design['kind'] ?? '');
        if ($kind !== 'standard' && !$this->usesLayoutCopy($design)) {
            return false;
        }
        return $this->store->getLayout($this->personalLayoutKey($design, $stationId)) !== null;
    }

    /** Before one station changes an older account-wide copy, every station gets that copy for itself. */
    private function writableLayoutKey(array $design, int $stationId): string
    {
        $key = $this->personalLayoutKey($design, $stationId);
        if ($stationId <= 0 || !$this->usesLayoutCopy($design) || $key !== $this->layoutKey($design, $stationId)) {
            return $key;
        }
        $legacy = $this->store->getLayout($key);
        if ($legacy !== null) {
            $ids = [$stationId => true];
            foreach ($this->requireWavelog()->listStations() as $station) {
                if (is_array($station) && (int) ($station['id'] ?? 0) > 0) {
                    $ids[(int) $station['id']] = true;
                }
            }
            $account = $this->store->accountId();
            foreach (array_keys($ids) as $id) {
                $target = Store::stationLayoutKey($key, $id);
                if ($this->store->getLayout($target) === null) {
                    $this->store->saveLayout($target, $legacy);
                    $this->store->copyLogo($account, $account, $key, $target);
                }
            }
            $this->store->clearLayout($key);
            $this->store->deleteLogo($account, $key);
        }
        return Store::stationLayoutKey($key, $stationId);
    }

    private function dropLayoutCopy(array $design, int $stationId): void
    {
        $key = $this->writableLayoutKey($design, $stationId);
        if ($this->hasLayoutCopy($design, $stationId)) {
            $this->store->dropDefaultDesignCopy($stationId, (string) $design['key']);
        }
        $this->store->clearLayout($key);
        $this->store->deleteLogo($this->store->accountId(), $key);
    }

    /** Saved shared layout of a standard card, otherwise the shipped default for that file. */
    private function sharedOrBundledLayout(array $design, string $key): ?array
    {
        $shared = $this->store->adoptSharedLayout($key);
        if ($shared !== null) {
            return $shared;
        }
        return CardLayout::bundledFor((string) ($design['file_name'] ?? ''), $this->config->cardsDir);
    }

    private function layoutFor(array $design, int $stationId): ?array
    {
        $key = $this->layoutKey($design, $stationId);
        $personal = $this->personalLayoutKey($design, $stationId);
        $layout = $this->store->getLayout($personal);
        if ($layout !== null && $this->usesLayoutCopy($design)) {
            $layout = $this->addStandardLogo($design, $key, $personal, $layout);
        }
        if ($layout === null && ($design['kind'] ?? '') === Store::DESIGN_BLANK) {
            $layout = $this->sharedOrBundledLayout($design, $key);
        }
        if ($layout === null) {
            return null;
        }
        $portrait = Cards::isPortrait((string) $design['path']);
        $layout = CardLayout::fitMarks($layout, $portrait ? Cards::A6_SHORT_PX : Cards::A6_LONG_PX);
        $logo = $this->activeLogoPath($design, $stationId);
        if (is_file($logo)) {
            $layout['logoPath'] = $logo;
        }
        return $layout;
    }

    /** Logo that belongs to sharedOrBundledLayout(): the shared one, or the shipped one with the shipped layout. */
    private function sharedOrBundledLogo(array $design, string $key): ?string
    {
        if ($this->store->adoptSharedLayout($key) !== null) {
            $path = $this->store->logoPath(Store::GLOBAL_ACCOUNT_ID, $key);
            return is_file($path) ? $path : null;
        }
        return CardLayout::bundledLogoFor((string) ($design['file_name'] ?? ''), $this->config->cardsDir);
    }

    /**
     * A personal copy that never had a logo receives the standard card's logo once.
     * The stored logo file remains afterwards, so a logo the user removes stays removed.
     */
    private function addStandardLogo(array $design, string $key, string $personal, array $layout): array
    {
        $owner = $this->store->accountId();
        if (is_file($this->store->logoPath($owner, $personal))) {
            return $layout;
        }
        $logo = $this->sharedOrBundledLogo($design, $key);
        if ($logo === null) {
            return $layout;
        }
        if (!CardLayout::hasLogo($layout)) {
            $element = null;
            foreach ($this->sharedOrBundledLayout($design, $key)['elements'] ?? [] as $candidate) {
                if (($candidate['type'] ?? '') === 'logo') {
                    $element = $candidate;
                    break;
                }
            }
            if ($element === null || count($layout['elements']) >= CardLayout::MAX_ELEMENTS) {
                return $layout;
            }
            $taken = array_column($layout['elements'], 'id');
            while (in_array($element['id'], $taken, true)) {
                $element['id'] = 'logo' . bin2hex(random_bytes(3));
            }
            $layout['elements'][] = $element;
            $layout = CardLayout::normalize($layout);
        }
        $this->store->saveLogo($owner, $personal, (string) file_get_contents($logo));
        $this->store->saveLayout($personal, $layout);
        return $layout;
    }

    /** Personal layout uses this account's logo; an inherited standard-card layout uses the shared or shipped logo. */
    private function activeLogoPath(array $design, int $stationId): string
    {
        $key = $this->layoutKey($design, $stationId);
        $personal = $this->personalLayoutKey($design, $stationId);
        if ($this->store->getLayout($personal) === null && ($design['kind'] ?? '') === Store::DESIGN_BLANK) {
            if ($this->store->adoptSharedLayout($key) !== null) {
                return $this->store->logoPath(Store::GLOBAL_ACCOUNT_ID, $key);
            }
            $bundled = $this->sharedOrBundledLogo($design, $key);
            if ($bundled !== null) {
                return $bundled;
            }
        }
        return $this->store->logoPath($this->store->accountId(), $personal);
    }

    /** Answer of a designer action; background requests from the editor get JSON. */
    private function designerResult(array $post, string $back, string $kind, string $message): Response
    {
        $qso = $post['qso_id'] ?? '';
        if (is_string($qso) && (isset(CardLayout::SAMPLES[$qso]) || ctype_digit($qso))) {
            $back .= '&qso_id=' . $qso;
        }
        $location = $this->localUrl($back . '&' . $kind . '=' . rawurlencode($message));
        if (($post['hintergrund'] ?? '') === '1') {
            $body = $kind === 'error' ? ['ok' => false, 'error' => $message] : ['ok' => true, 'location' => $location];
            return Response::bytes((string) json_encode($body), 'application/json; charset=UTF-8', $kind === 'error' ? 400 : 200);
        }
        return Response::redirect($location);
    }

    /** Before a used standard card disappears, each personal layout keeps its own image and fields. */
    private function keepPersonalCopies(array $design): void
    {
        $key = 'd:' . (string) $design['id'];
        $path = $this->store->designFilePath($design);
        $bytes = is_file($path) ? (string) file_get_contents($path) : '';
        if ($bytes === '') {
            return;
        }
        $previous = $this->store->accountId();
        foreach ($this->store->layoutsForDesign($key) as $row) {
            $copyId = $this->store->copyDesignToAccount($row['account_id'], (string) $design['name'], $bytes);
            $from = $row['design_key'];
            $this->store->moveLayout($row['account_id'], $from, 'd:' . $copyId);
            $this->store->copyLogo($row['account_id'], $row['account_id'], $from, 'd:' . $copyId);
            $this->store->deleteLogo($row['account_id'], $from);
            $this->store->moveDefaultDesign($row['account_id'], (string) $design['id'], (string) $copyId, $from === $key ? null : (int) substr($from, strlen($key) + 1));
        }
        $this->store->useAccount($previous);
        $this->store->clearSharedLayout($key);
    }

    private function cardDesignerPage(array $query): Response
    {
        $stationId = (int) ($query['station_id'] ?? 0);
        $designKey = self::designKey($query['design'] ?? null);
        $stations = [];
        $station = null;
        $loadError = null;
        try {
            $client = $this->requireWavelog();
            $stations = $client->listStations();
            $client->ensureSupportedVersion($stations);
            $stations = $this->withStationQthAll($stations);
            $station = $stations !== [] ? $this->selectStation($stations, $stationId > 0 ? $stationId : null, $client) : null;
        } catch (WavelogError $exc) {
            $loadError = $this->pageWavelogError($exc);
        }
        $currentStationId = $station !== null ? (int) $station['id'] : $stationId;
        if ($designKey === '') {
            $designKey = $currentStationId > 0 ? ($this->preselectedDesignKey($currentStationId) ?? self::STANDARD_DESIGN_KEY) : '';
        }
        $design = $designKey !== '' ? $this->resolveDesign($designKey, $currentStationId, $station) : null;
        if ($design === null) {
            $quietSync = $this->adminSyncDisabled() && $loadError === null && $this->wavelog === null;
            return Response::html($this->render('card_designer', [
                'stations' => $stations,
                'station' => $station,
                'design' => null,
                'layout' => null,
                'qsos' => [],
                'qso' => null,
                'values' => [],
                'fields' => self::fieldLabels(),
                'fonts' => self::fontLabels(),
                'has_layout' => false,
                'notice' => null,
                'error' => $loadError ?? ($quietSync ? null : I18n::t('msg.not_found_design')),
            ]), ($loadError !== null || $quietSync) ? 200 : 404);
        }
        $qsos = [];
        $qso = null;
        $wanted = (int) ($query['qso_id'] ?? 0);
        $sampleOffered = $this->isAdmin();
        $choice = is_string($query['qso_id'] ?? null) ? $query['qso_id'] : '';
        $sample = !$sampleOffered ? '' : (isset(CardLayout::SAMPLES[$choice]) ? $choice : ($wanted <= 0 && $this->auth !== null ? 'beispiel' : ''));
        try {
            $client = $this->requireWavelog();
            $qsos = $client->listQsos($currentStationId);
            foreach ($qsos as $item) {
                if ($wanted > 0 && (int) ($item['id'] ?? 0) === $wanted) {
                    $qso = $item;
                    break;
                }
            }
            if ($qso === null && $qsos !== [] && $sample === '') {
                $qso = $qsos[0];
            }
            if ($qso !== null) {
                $qso = $client->getQso((int) $qso['id']);
            }
        } catch (WavelogError $exc) {
            $loadError = $this->pageWavelogError($exc);
        }
        $values = [];
        if ($qso !== null && $station !== null) {
            $values = CardLayout::values($this->cardFieldsFor($qso, $station), $qso);
        } elseif ($sampleOffered) {
            $sample = $sample !== '' ? $sample : 'beispiel';
            $values = CardLayout::values(...CardLayout::sample($station, CardLayout::SAMPLES[$sample]));
        }
        $layout = $this->layoutFor($design, $currentStationId);
        $layoutView = $layout ?? ['elements' => []];
        unset($layoutView['logoPath']);
        $logoPath = $this->activeLogoPath($design, $currentStationId);
        return Response::html($this->render('card_designer', [
            'stations' => $stations,
            'station' => $station,
            'design' => $design,
            'design_portrait' => Cards::isPortrait($design['path']),
            'layout' => $layoutView,
            'has_layout' => $layout !== null,
            'layout_personal' => $this->store->getLayout($this->personalLayoutKey($design, $currentStationId)) !== null
                || ($this->isAdmin() && ($design['kind'] ?? '') === Store::DESIGN_BLANK && $this->store->getSharedLayout($this->layoutKey($design, $currentStationId)) !== null),
            'is_admin' => $this->isAdmin(),
            'logo_url' => is_file($logoPath)
                ? $this->localUrl('/kartendesigner/logo?design=' . rawurlencode((string) $design['key']) . '&station_id=' . $currentStationId)
                : '',
            'qsos' => array_slice($qsos, 0, 40),
            'qso' => $qso,
            'sample_offered' => $sampleOffered,
            'sample' => $sample,
            'values' => $values,
            'fields' => self::fieldLabels(),
            'fonts' => self::fontLabels(),
            'notice' => isset($query['notice']) ? (string) $query['notice'] : null,
            'error' => $loadError ?? $this->shownPageError(isset($query['error']) ? (string) $query['error'] : null),
        ]));
    }

    private function cardDesignerPreview(array $query): Response
    {
        $stationId = (int) ($query['station_id'] ?? 0);
        $choice = is_string($query['qso_id'] ?? null) ? $query['qso_id'] : '';
        if (isset(CardLayout::SAMPLES[$choice])) {
            $station = $this->isAdmin() && $stationId > 0 ? $this->tryLoadStation($stationId) : null;
            $design = $this->isAdmin() ? $this->resolveDesign(self::designKey($query['design'] ?? null), $stationId, $station) : null;
            if ($design === null) {
                return new Response(404, I18n::t('msg.qso_missing'), ['Content-Type' => 'text/plain; charset=UTF-8']);
            }
            [$fields, $qso] = CardLayout::sample($station, CardLayout::SAMPLES[$choice]);
            $png = Cards::render($design['path'], $fields, $this->layoutFor($design, $stationId), $qso);
            return new Response(200, $png, ['Content-Type' => 'image/png', 'Cache-Control' => 'no-store']);
        }
        try {
            $client = $this->requireWavelog();
            $station = $this->withStationQth($client->getStation($stationId), $stationId);
            $design = $this->resolveDesign(self::designKey($query['design'] ?? null), $stationId, $station);
            if ($design === null) {
                return new Response(404, I18n::t('msg.design_missing_plain'), ['Content-Type' => 'text/plain; charset=UTF-8']);
            }
            $qsoId = (int) ($query['qso_id'] ?? 0);
            $qso = $qsoId > 0 ? $client->getQso($qsoId) : null;
            if ($qso === null) {
                return new Response(404, I18n::t('msg.qso_missing'), ['Content-Type' => 'text/plain; charset=UTF-8']);
            }
            $png = Cards::render($design['path'], $this->cardFieldsFor($qso, $station), $this->layoutFor($design, $stationId), $qso);
        } catch (WavelogError $exc) {
            return new Response(502, $this->pageWavelogError($exc) ?? '', ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        return new Response(200, $png, ['Content-Type' => 'image/png', 'Cache-Control' => 'no-store']);
    }

    private function saveCardLayout(array $post): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        $designKey = self::designKey($post['design'] ?? null);
        $design = $this->resolveDesign($designKey, $stationId);
        $back = '/kartendesigner?station_id=' . $stationId . '&design=' . rawurlencode($designKey);
        if ($design === null) {
            return $this->designerResult($post, $back, 'error', I18n::t('msg.not_found_design'));
        }
        try {
            $layout = CardLayout::normalize((string) ($post['layout'] ?? ''));
            if ($layout['elements'] === []) {
                throw new \InvalidArgumentException(I18n::t('msg.layout_minimum'));
            }
            $portrait = Cards::isPortrait((string) $design['path']);
            $layout = CardLayout::fitMarks($layout, $portrait ? Cards::A6_SHORT_PX : Cards::A6_LONG_PX);
            $key = $this->layoutKey($design, $stationId);
            $personal = $this->writableLayoutKey($design, $stationId);
            $shared = ($design['kind'] ?? '') === Store::DESIGN_BLANK && $this->isAdmin();
            $owner = $shared ? Store::GLOBAL_ACCOUNT_ID : $this->store->accountId();
            $target = $shared ? $key : $personal;
            $inherits = ($design['kind'] ?? '') === Store::DESIGN_BLANK && !is_file($this->store->logoPath($owner, $target))
                && ($shared ? $this->store->adoptSharedLayout($key) === null : $this->store->getLayout($personal) === null);
            if ($inherits && !CardLayout::hasLogo($layout) && !$shared) {
                // Remembers that this copy was offered the logo and the user removed it.
                $inherited = $this->sharedOrBundledLogo($design, $key);
                if ($inherited !== null) {
                    $this->store->saveLogo($owner, $target, (string) file_get_contents($inherited));
                }
            }
            if (CardLayout::hasLogo($layout)) {
                if (($design['kind'] ?? '') === Store::DESIGN_BLANK && !is_file($this->store->logoPath($owner, $target))
                    && (!$shared || $inherits)) {
                    $inherited = $this->sharedOrBundledLogo($design, $key);
                    if ($inherited !== null) {
                        $this->store->saveLogo($owner, $target, (string) file_get_contents($inherited));
                    }
                }
                if (!is_file($this->store->logoPath($owner, $shared ? $key : $personal))) {
                    throw new \InvalidArgumentException(I18n::t('msg.logo_missing'));
                }
            }
            if ($shared) {
                $this->store->saveSharedLayout($key, $layout);
                $this->store->clearLayout($key);
            } else {
                $this->store->saveLayout($personal, $layout);
            }
        } catch (\InvalidArgumentException | WavelogError $exc) {
            return $this->designerResult($post, $back, 'error', $exc->getMessage());
        }
        $note = ($design['kind'] ?? '') === 'blank'
            ? I18n::t($this->isAdmin() ? 'msg.layout_saved_blank_admin' : 'msg.layout_saved_blank', (string) $design['name'])
            : I18n::t('msg.layout_saved', (string) $design['name']);
        return $this->designerResult($post, $back, 'notice', $note);
    }

    private function clearCardLayout(array $post): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        $designKey = self::designKey($post['design'] ?? null);
        $design = $this->resolveDesign($designKey, $stationId);
        $back = '/kartendesigner?station_id=' . $stationId . '&design=' . rawurlencode($designKey);
        if ($design === null) {
            return Response::redirect($this->localUrl($back . '&error=' . rawurlencode(I18n::t('msg.not_found_design'))));
        }
        $key = $this->layoutKey($design, $stationId);
        if (($design['kind'] ?? '') === Store::DESIGN_BLANK && $this->isAdmin()) {
            $this->store->clearSharedLayout($key);
            $this->store->deleteLogo(Store::GLOBAL_ACCOUNT_ID, $key);
        }
        try {
            $this->dropLayoutCopy($design, $stationId);
        } catch (WavelogError $exc) {
            $shown = $this->pageWavelogError($exc);
            return Response::redirect($this->localUrl($back . ($shown !== null ? '&error=' . rawurlencode($shown) : '')));
        }
        return Response::redirect($this->localUrl($back . '&notice=' . rawurlencode(I18n::t('msg.layout_removed'))));
    }

    private function showCardLogo(array $query): Response
    {
        $stationId = (int) ($query['station_id'] ?? 0);
        $design = $this->resolveDesign(self::designKey($query['design'] ?? null), $stationId);
        if ($design === null) {
            return new Response(404, '');
        }
        $path = $this->activeLogoPath($design, $stationId);
        if (!is_file($path)) {
            return new Response(404, '');
        }
        return new Response(200, (string) file_get_contents($path), [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function uploadCardLogo(array $post, array $files): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        $designKey = self::designKey($post['design'] ?? null);
        $design = $this->resolveDesign($designKey, $stationId);
        $back = '/kartendesigner?station_id=' . $stationId . '&design=' . rawurlencode($designKey);
        if ($design === null) {
            return $this->designerResult($post, $back, 'error', I18n::t('msg.not_found_design'));
        }
        try {
            $file = $files['logo'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new \InvalidArgumentException(I18n::t('msg.logo_choose'));
            }
            $content = (string) file_get_contents((string) $file['tmp_name']);
            $png = $this->normalizeLogo($content, isset($file['type']) ? (string) $file['type'] : null);
            $key = $this->layoutKey($design, $stationId);
            $personal = $this->writableLayoutKey($design, $stationId);
            $shared = ($design['kind'] ?? '') === Store::DESIGN_BLANK && $this->isAdmin();
            $owner = $shared ? Store::GLOBAL_ACCOUNT_ID : $this->store->accountId();
            $layout = $shared ? $this->store->adoptSharedLayout($key) : $this->store->getLayout($personal);
            if ($layout === null && ($design['kind'] ?? '') === Store::DESIGN_BLANK) {
                $layout = $this->sharedOrBundledLayout($design, $key);
            }
            if (($post['leer'] ?? '') === '1') {
                // The editor was emptied; an empty layout cannot be saved on its own.
                $layout = ['elements' => []];
            }
            $layout ??= ['elements' => []];
            if (!CardLayout::hasLogo($layout)) {
                $layout['elements'][] = [
                    'id' => 'logo1', 'type' => 'logo', 'x' => 0.74, 'y' => 0.06, 'w' => 0.18,
                ];
            }
            $layout = CardLayout::normalize($layout);
            $this->store->saveLogo($owner, $shared ? $key : $personal, $png);
            if ($shared) {
                $this->store->saveSharedLayout($key, $layout);
                $this->store->clearLayout($key);
            } else {
                $this->store->saveLayout($personal, $layout);
            }
        } catch (\Throwable $exc) {
            return $this->designerResult($post, $back, 'error', self::userFacingError($exc));
        }
        return $this->designerResult($post, $back, 'notice', I18n::t('msg.logo_saved'));
    }

    private function normalizeLogo(string $content, ?string $contentType): string
    {
        if (strlen($content) > 2 * 1024 * 1024) {
            throw new \InvalidArgumentException(I18n::t('msg.logo_too_large'));
        }
        $allowed = ['image/png', 'image/jpeg', 'image/webp'];
        $detected = $contentType;
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = $finfo->buffer($content) ?: $contentType;
        }
        if (!in_array($detected, $allowed, true)) {
            throw new \InvalidArgumentException(I18n::t('msg.logo_format'));
        }
        $image = @imagecreatefromstring(Cards::withoutColorProfile($content));
        if ($image === false) {
            throw new \InvalidArgumentException(I18n::t('msg.logo_invalid'));
        }
        if (imagesx($image) > 2000 || imagesy($image) > 2000) {
            throw new \InvalidArgumentException(I18n::t('msg.logo_pixels'));
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    private function showFlag(string $code): Response
    {
        $path = OriginCountry::flagFile($code);
        if (!is_file($path)) {
            return new Response(404, '');
        }
        return new Response(200, (string) file_get_contents($path), [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /** @return array<string, mixed> */
    private function storedQsoFor(int $qsoId): array
    {
        if ($qsoId < 1) {
            return [];
        }
        $send = $this->store->latestByQso($qsoId);
        if ($send === null) {
            return [];
        }
        $qso = json_decode((string) ($send['qso_json'] ?? ''), true);
        return is_array($qso) ? $qso : [];
    }

    private function showLogo(string $file, string $type = 'image/png'): Response
    {
        $path = QSLMAIL_ROOT . '/assets/' . $file;
        if (!is_file($path)) {
            return new Response(404, '');
        }
        return new Response(200, (string) file_get_contents($path), [
            'Content-Type' => $type,
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /** Without a design in the link the preview shows the preselected one, as the send form does. */
    private function previewDesign(string $designKey, int $stationId, ?array $station): ?array
    {
        $key = $designKey !== '' ? $designKey : ($this->preselectedDesignKey($stationId) ?? self::STANDARD_DESIGN_KEY);
        return $this->resolveDesign($key, $stationId, $station);
    }

    private function previewPage(int $qsoId, int $stationId, string $designKey = ''): Response
    {
        $client = $this->requireWavelog();
        $station = $this->withStationQth($client->getStation($stationId), $stationId);
        $design = $this->previewDesign($designKey, $stationId, $station);
        if ($design === null) {
            return Response::html(I18n::t('msg.design_unavailable_plain'), 404);
        }
        $qso = $client->getQso($qsoId);
        $contact = $this->resolveContactNames($qso, true, null);
        return Response::html($this->render('preview', [
            'station' => $station,
            'qso' => $qso,
            'fields' => $this->cardFieldsFor($qso, $station, $contact),
            'design' => $design,
            'design_portrait' => Cards::isPortrait($design['path']),
        ]));
    }

    private function previewCard(int $qsoId, int $stationId, string $designKey = ''): Response
    {
        $client = $this->requireWavelog();
        $station = $this->withStationQth($client->getStation($stationId), $stationId);
        $design = $this->previewDesign($designKey, $stationId, $station);
        if ($design === null) {
            return new Response(404, I18n::t('msg.design_missing_plain'), ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $qso = $client->getQso($qsoId);
        $png = Cards::render($design['path'], $this->cardFieldsFor($qso, $station), $this->layoutFor($design, $stationId), $qso);
        return new Response(200, $png, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function saveCardOptions(array $post): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        $saved = $this->persistPostedCardOptions($post);
        if (self::toBool($post['ajax'] ?? false)) {
            return Response::bytes(
                json_encode(['ok' => true, 'saved' => $saved], JSON_THROW_ON_ERROR),
                'application/json; charset=UTF-8'
            );
        }
        return Response::redirect($this->localUrl('/?station_id=' . $stationId . '&notice=' . rawurlencode(I18n::t('msg.fields_saved'))));
    }

    private function sendCards(array $post): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        $this->persistPostedCardOptions($post);
        $selected = $post['qso_id'] ?? [];
        if (!is_array($selected)) {
            $selected = [$selected];
        }
        $selected = array_map('intval', $selected);
        $refuse = fn(string $message): Response => Response::redirect($this->localUrl('/?station_id=' . $stationId . '&error=' . rawurlencode($message)));
        if ($selected === []) {
            return $refuse(I18n::t('msg.no_qsos'));
        }
        $designKey = self::designKey($post['design'] ?? null);
        if ($designKey === '') {
            return $refuse(I18n::t('msg.need_design'));
        }
        if (!self::toBool($post['design_confirmed'] ?? false)) {
            return $refuse(I18n::t('msg.design_unconfirmed'));
        }
        try {
            $client = $this->requireWavelog();
            $stations = $client->listStations();
            $client->ensureSupportedVersion($stations);
            $station = $this->withStationQth($client->getStation($stationId), $stationId);
        } catch (WavelogError $exc) {
            return $refuse($this->pageWavelogError($exc) ?? I18n::t('overview.sync_off'));
        }
        $design = $this->resolveDesign($designKey, $stationId, $station);
        $designBytes = $design !== null ? @file_get_contents($design['path']) : false;
        if ($design === null || !is_string($designBytes) || $designBytes === '') {
            return $refuse(I18n::t('msg.design_unavailable'));
        }
        $this->store->setSetting(Store::designChoiceSetting($stationId), $design['key']);

        $sent = 0;
        $skipped = [];
        $failed = [];
        $template = $this->store->sendMailTemplate(MailTemplates::KIND_PSE);
        $runId = $this->store->startRun($stationId, $design['design_id'], $design['name']);
        $layout = $this->layoutFor($design, $stationId);
        try {
            [$sent, $skipped, $failed] = $this->sendRun($client, $station, $stationId, $selected, $template, $design, $designBytes, $runId, $layout);
        } finally {
            $this->store->finishRun($runId);
        }

        $parts = [I18n::t('msg.sent', $sent, (string) $design['name'])];
        if ($skipped !== []) {
            $parts[] = I18n::t('msg.skipped_mail', implode(', ', $skipped));
        }
        if ($failed !== []) {
            $parts[] = I18n::t('msg.send_errors', implode('; ', $failed));
        }
        $key = ($failed !== [] && $sent === 0) ? 'error' : 'notice';
        return Response::redirect($this->localUrl('/?station_id=' . $stationId . '&' . $key . '=' . rawurlencode(implode(' · ', $parts))));
    }

    /**
     * One send run: every card of the run is rendered from the same design bytes, read once before
     * the run, so renaming or removing the design meanwhile cannot change cards halfway through.
     *
     * @param list<int> $selected
     * @return array{0:int,1:list<string>,2:list<string>}
     */
    private function sendRun(
        WavelogApi $client,
        array $station,
        int $stationId,
        array $selected,
        array $template,
        array $design,
        string $designBytes,
        int $runId,
        ?array $layout = null,
        ?array &$request = null,
    ): array {
        $sent = 0;
        $skipped = [];
        $failed = [];
        foreach ($selected as $qsoId) {
            $recordToken = null;
            $mailSent = false;
            try {
                $qso = $client->getQso($qsoId);
                [$email, $source] = $request !== null ? [$request['email'], 'request'] : $this->resolvePartnerOrLookup($qso);
                $call = (string) ($qso['call'] ?? $qsoId);
                if ($email === null) {
                    $skipped[] = $call;
                    continue;
                }
                $contact = $this->resolveContactNames($qso, true, null);
                $fields = $this->cardFieldsFor($qso, $station, $contact);
                $thanks = $request !== null && $request['received'];
                $kind = MailTemplates::kindForFields($fields);
                $template = $this->store->sendMailTemplate($kind);
                if ($thanks) {
                    $fields['pse_qsl'] = false;
                    $fields['tnx_qsl'] = true;
                    $template = MailTemplates::thanksTemplate($template, $this->store->thanksMail());
                }
                $png = Cards::renderBytes($designBytes, $fields, $layout, $qso);
                $record = $this->store->createSend(
                    (int) $qso['id'],
                    $stationId,
                    $call,
                    $email,
                    $source,
                    $png,
                    $qso,
                    $fields['first_name'],
                    $fields['last_name'],
                    (int) $template['id'],
                    Store::STATUS_PENDING,
                    '',
                    $runId,
                    $design['design_id'],
                    $design['name'],
                    (string) ($station['callsign'] ?? ''),
                    !empty($fields['tnx_qsl']),
                );
                $recordToken = (string) $record['token'];
                $confirmUrl = ($thanks || !empty($fields['tnx_qsl'])) ? '' : $this->confirmUrl($recordToken);
                $reply = !$thanks && $this->inboxActive()
                    ? SmtpMailer::replyHeaders($this->config, $this->store->assignReplyKey($recordToken))
                    : null;
                $message = SmtpMailer::build(
                    $this->config->smtpFrom !== '' ? $this->config->smtpFrom : 'qsl@localhost',
                    $email,
                    (string) ($station['callsign'] ?? ''),
                    $call,
                    $confirmUrl,
                    $png,
                    $fields['first_name'],
                    $fields['last_name'],
                    $template,
                    $fields,
                    (string) $record['card_name'],
                    $reply,
                );
                $this->mailer?->send($message);
                $this->store->markSent($recordToken);
                $mailSent = true;
                if ($request !== null) {
                    $request['token'] = $recordToken;
                    if ($thanks) {
                        $this->store->saveCardOptions((int) $qso['id'], false, true, $fields['comment']);
                    }
                }
                $this->store->logEvent(
                    Store::EVENT_CARD_SENT,
                    (int) $qso['id'],
                    $stationId,
                    $call,
                    self::qsoSummaryFromArray($qso),
                    ($request !== null ? 'QSL-Karte auf Anfrage per E-Mail verschickt · Design: ' : 'QSL-Karte per E-Mail verschickt · Design: ') . $design['name'] . ' · Versandlauf ' . $runId,
                );
                $client->patchQso((int) $qso['id'], self::wavelogSendPatch($fields));
                if (!empty($fields['tnx_qsl'])) {
                    $this->confirmInWavelog($this->store->getByToken($recordToken) ?? $record);
                }
                $sent++;
            } catch (\Throwable $exc) {
                if ($recordToken !== null && !$mailSent) {
                    $this->store->markFailed($recordToken, $exc->getMessage());
                }
                $failed[] = $qsoId . ': ' . $exc->getMessage();
            }
        }
        return [$sent, $skipped, $failed];
    }

    /** @return array{0:string,1:bool} resolved language code and whether it was chosen explicitly */
    private function resolveConfirmLang(array $query, array $post, ?string $acceptLanguage): array
    {
        $requested = isset($query['lang']) ? (string) $query['lang'] : (isset($post['lang']) ? (string) $post['lang'] : null);
        $explicit = ConfirmI18n::normalizeCode($requested) !== null;
        return [ConfirmI18n::resolve($requested, $acceptLanguage), $explicit];
    }

    private function confirmHtmlResponse(string $html): Response
    {
        return new Response(200, $html, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Vary' => 'Accept-Language',
        ]);
    }

    /** @return array<string, mixed> */
    private function confirmLangContext(string $lang, bool $langAuto, string $routePath, array $extraQuery = []): array
    {
        $meta = ConfirmI18n::languageMeta($lang);
        $switchUrls = [];
        foreach (ConfirmI18n::LANGUAGES as $code => $item) {
            $params = array_merge($extraQuery, ['lang' => $code]);
            $switchUrls[$code] = $this->localUrl($routePath . '?' . http_build_query($params));
        }
        return [
            'lang' => $meta['code'],
            'lang_auto' => $langAuto,
            'html_lang' => $meta['html_lang'],
            'dir' => $meta['dir'],
            't' => ConfirmI18n::messages($meta['code']),
            'languages' => ConfirmI18n::LANGUAGES,
            'lang_urls' => $switchUrls,
        ];
    }

    private function confirmPreviewPage(array $query, array $post, bool $fromPost = false, ?string $acceptLanguage = null): Response
    {
        [$lang, $langExplicit] = $this->resolveConfirmLang($query, $post, $acceptLanguage);
        $this->useConfirmHelpLanguage($lang);
        $messages = ConfirmI18n::messages($lang);
        $stationId = (int) ($query['station_id'] ?? ($post['station_id'] ?? 0));
        $station = $this->tryLoadStation($stationId);
        $effectiveStationId = $station !== null ? (int) ($station['id'] ?? $stationId) : $stationId;
        $sampleFields = MailTemplates::sampleFields($station);
        $designPath = $this->designPathFor($effectiveStationId, $station);
        $extraQuery = $effectiveStationId > 0 ? ['station_id' => $effectiveStationId] : [];
        $cardSuffix = $extraQuery !== [] ? '?' . http_build_query($extraQuery) : '';
        $formQuery = array_merge($extraQuery, ['lang' => $lang]);
        $notice = $fromPost ? $messages['notice_preview_post'] : $messages['notice_preview'];

        return $this->confirmHtmlResponse($this->render('confirm', array_merge(
            $this->confirmLangContext($lang, !$langExplicit && !$fromPost, '/bestaetigen/vorschau', $extraQuery),
            [
                'record' => [
                    'token' => 'vorschau',
                    'callsign' => (string) $sampleFields['to_radio'],
                    'confirmed_at' => null,
                    'uploaded_at' => null,
                ],
                'preview_mode' => true,
                'sample_fields' => $sampleFields,
                'station_id' => $effectiveStationId,
                'card_url' => $this->localUrl('/bestaetigen/vorschau/karte' . $cardSuffix),
                'form_action' => $this->localUrl('/bestaetigen/vorschau?' . http_build_query($formQuery)),
                'card_portrait' => Cards::isPortrait($designPath),
                'error' => null,
                'notice' => $notice,
            ]
        )));
    }

    private function confirmPreviewCard(array $query): Response
    {
        $stationId = (int) ($query['station_id'] ?? 0);
        $station = $this->tryLoadStation($stationId);
        $effectiveStationId = $station !== null ? (int) ($station['id'] ?? $stationId) : $stationId;
        $sampleFields = MailTemplates::sampleFields($station);
        $designPath = $this->designPathFor($effectiveStationId, $station);
        $designKey = $this->preselectedDesignKey($effectiveStationId) ?? self::STANDARD_DESIGN_KEY;
        $design = $this->resolveDesign($designKey, $effectiveStationId, $station);
        $png = Cards::render($designPath, $sampleFields, $design !== null ? $this->layoutFor($design, $effectiveStationId) : null);
        return new Response(200, $png, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function confirmPage(string $token, array $query = [], ?string $acceptLanguage = null): Response
    {
        [$lang, $langExplicit] = $this->resolveConfirmLang($query, [], $acceptLanguage);
        $this->useConfirmHelpLanguage($lang);
        $messages = ConfirmI18n::messages($lang);
        $routePath = '/bestaetigen/' . rawurlencode($token);
        $langContext = $this->confirmLangContext($lang, !$langExplicit, $routePath);
        $record = $this->activeSendByToken($token);
        if ($record === null) {
            return $this->confirmHtmlResponse($this->render('confirm', array_merge($langContext, [
                'record' => null,
                'error' => $messages['err_invalid_link'],
                'notice' => null,
            ])));
        }
        return $this->confirmHtmlResponse($this->render('confirm', array_merge($langContext, [
            'record' => $record,
            'tnx_closed' => self::sendIsTnx($record),
            'form_action' => $this->localUrl($routePath . '?' . http_build_query(['lang' => $lang])),
            'card_portrait' => $this->recordCardIsPortrait($record),
            'error' => null,
            'notice' => null,
        ])));
    }

    private function confirmCard(string $token): Response
    {
        $record = $this->activeSendByToken($token);
        if ($record === null || empty($record['card_name'])) {
            return new Response(404, '');
        }
        return Response::bytes($this->store->cardBytes((string) $record['card_name']), 'image/png');
    }

    private function confirmReceipt(
        string $token,
        array $query = [],
        array $post = [],
        array $files = [],
        ?string $acceptLanguage = null,
    ): Response {
        [$lang] = $this->resolveConfirmLang($query, $post, $acceptLanguage);
        $this->useConfirmHelpLanguage($lang);
        $messages = ConfirmI18n::messages($lang);
        $routePath = '/bestaetigen/' . rawurlencode($token);
        $langContext = $this->confirmLangContext($lang, false, $routePath);
        $record = $this->activeSendByToken($token);
        if ($record === null) {
            return $this->confirmHtmlResponse($this->render('confirm', array_merge($langContext, [
                'record' => null,
                'error' => $messages['err_invalid_link'],
                'notice' => null,
            ])));
        }
        $error = null;
        $notice = null;
        try {
            $uploaded = false;
            $card = $files['card'] ?? null;
            if (is_array($card) && ($card['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && ($card['name'] ?? '') !== '') {
                $content = (string) file_get_contents($card['tmp_name']);
                $this->validateUpload($card['type'] ?? null, $content, $messages);
                $this->store->saveUpload($token, (string) $card['name'], $content);
                $uploaded = true;
            }
            $needsConfirm = empty($record['confirmed_at']);
            $qsoSummary = self::qsoSummaryFromRecord($record);
            if ($uploaded || $needsConfirm) {
                $replyDetail = $uploaded && $needsConfirm
                    ? 'Bestätigung mit hochgeladener Karte'
                    : ($uploaded ? 'Gegenkarte hochgeladen' : 'Erhalt bestätigt');
                $this->store->logEvent(
                    Store::EVENT_REPLY_RECEIVED,
                    (int) $record['qso_id'],
                    (int) ($record['station_id'] ?? 0),
                    (string) ($record['callsign'] ?? ''),
                    $qsoSummary,
                    $replyDetail,
                );
            }
            if ($uploaded) {
                $this->notifyAccount((int) ($record['account_id'] ?? $this->store->accountId()), Store::NOTICE_RECEIVED, (string) ($record['callsign'] ?? ''));
            }
            if ($needsConfirm) {
                $this->confirmInWavelog($record);
            }
            $notice = $messages['notice_confirmed'];
        } catch (\Throwable $exc) {
            // Missing or revoked tokens are the owner's business; the visitor only learns to retry later.
            $revoked = $exc instanceof WavelogError && (
                $exc->getMessage() === AccountWavelog::REVOKED_MESSAGE
                || $exc->getMessage() === I18n::t('wavelog.revoked')
            );
            $error = $exc instanceof WavelogError && ($this->wavelog === null || $revoked)
                ? ($messages['err_log_later'] ?? I18n::t('msg.confirm_wavelog_failed'))
                : $exc->getMessage();
        }
        $record = $this->store->getByToken($token);
        return $this->confirmHtmlResponse($this->render('confirm', array_merge($langContext, [
            'record' => $record,
            'tnx_closed' => $record !== null && self::sendIsTnx($record),
            'form_action' => $this->localUrl($routePath . '?' . http_build_query(['lang' => $lang])),
            'card_portrait' => $record !== null ? $this->recordCardIsPortrait($record) : false,
            'error' => $error,
            'notice' => $notice,
        ])));
    }

    private function confirmInWavelog(array $record, ?string $date = null): void
    {
        if (!empty($record['confirmed_at'])) {
            return;
        }
        $client = $this->requireWavelog();
        $client->patchQso((int) $record['qso_id'], [
            'qsl_rcvd' => 'Y',
            'qsl_rcvd_via' => 'E',
            'qslrdate' => $date ?? date('Y-m-d'),
        ]);
        $this->store->markConfirmed((string) $record['token']);
        $this->logForRecord($record, Store::EVENT_WAVELOG_CONFIRMED, 'Erhalt in Wavelog bestätigt (qsl_rcvd=Y)');
    }

    private function logForRecord(array $record, string $eventType, string $detail): void
    {
        $this->store->logEvent(
            $eventType,
            (int) $record['qso_id'],
            (int) ($record['station_id'] ?? 0),
            (string) ($record['callsign'] ?? ''),
            self::qsoSummaryFromRecord($record),
            $detail,
        );
    }

    /** The admin switch wins over [inbox] enabled once it has been used. */
    public function inboxSwitchedOn(): bool
    {
        $stored = $this->store->getGlobalSetting(self::SETTING_INBOX_ENABLED);
        return $stored === null ? $this->config->inboxEnabled : $stored === '1';
    }

    public function inboxActive(): bool
    {
        return $this->config->inboxConfigured() && $this->inboxSwitchedOn();
    }

    /** @var list<string> */
    private const NOTICE_TEXT_KEYS = ['mail_subject', 'mail_received', 'mail_requested', 'mail_footer'];

    /** @var array<string, int> Body limits include the HTML markup. */
    private const NOTICE_TEXT_LIMITS = [
        'mail_subject' => 180,
        'mail_received' => 5000,
        'mail_requested' => 5000,
        'mail_footer' => 5000,
    ];

    private function noticeTextsPage(array $query, ?array $draft = null, ?string $error = null, int $status = 200): Response
    {
        if (!$this->isAdmin()) {
            return $this->accessDenied(I18n::t('msg.admin_only'), 403);
        }
        $stationId = (int) ($query['station_id'] ?? 0);
        $sample = MailTemplates::variablesFromFields(MailTemplates::sampleFields($this->tryLoadStation($stationId)), '');
        $sample['{{qsl_card}}'] = $sample['{{qsl_karte}}'] = '';
        $logoUrl = $this->localUrl('/app-logo');
        $url = $this->config->resolvedPublicBaseUrl() . '/erhaltene-karten';
        $texts = $draft ?? $this->noticeTextFormValues();
        $defaults = [];
        $previews = [];
        foreach (array_keys(I18n::languages()) as $language) {
            foreach (self::NOTICE_TEXT_KEYS as $key) {
                $defaults[$language][$key] = self::noticeFormValue($key, I18n::text($language, 'notice.' . $key));
            }
            $pick = static fn(string $key): string => ($texts[$language][$key] ?? '') !== '' ? $texts[$language][$key] : $defaults[$language][$key];
            $call = $sample['{{callsign}}'];
            $previews[$language] = [
                'subject' => MailTemplates::replaceNoticeSubject($pick('mail_subject'), $sample),
                'html' => MailTemplates::renderNotice($pick('mail_received'), $sample, $call, false, $logoUrl)['html']
                    . MailTemplates::renderNotice($pick('mail_requested'), $sample, $call, false, $logoUrl)['html']
                    . MailTemplates::renderNotice($pick('mail_footer'), $sample, $url, true, $logoUrl)['html'],
            ];
        }
        return Response::html($this->render('notice_texts', [
            'texts' => $texts,
            'defaults' => $defaults,
            'previews' => $previews,
            'sample_variables' => $sample,
            'preview_logo_url' => $logoUrl,
            'received_url' => $url,
            'languages' => I18n::languages(),
            'variables' => self::translatedVariables(),
            'notice' => isset($query['gespeichert']) ? I18n::t('notices.saved') : null,
            'error' => $error ?? (isset($query['fehler']) ? I18n::t('notices.error') : null),
            'station_id' => $stationId,
        ]), $status);
    }

    /** The subject stays one plain line; every other notice text is sanitized HTML. */
    private static function noticeFormValue(string $key, string $value): string
    {
        return $key === 'mail_subject'
            ? trim((string) preg_replace('/[\r\n]+/', ' ', $value))
            : MailTemplates::noticeHtml($value);
    }

    private function saveNoticeTexts(array $post): Response
    {
        if (!$this->isAdmin()) {
            return $this->accessDenied(I18n::t('msg.admin_only'), 403);
        }
        $draft = [];
        foreach (array_keys(I18n::languages()) as $language) {
            foreach (self::NOTICE_TEXT_KEYS as $key) {
                $raw = $post[$language . '_' . $key] ?? '';
                $draft[$language][$key] = self::noticeFormValue($key, is_string($raw) ? $raw : '');
            }
        }
        $problem = $this->noticeTextProblem($draft);
        if ($problem !== null) {
            return $this->noticeTextsPage(['station_id' => (string) (int) ($post['station_id'] ?? 0)], $draft, $problem, 400);
        }
        foreach ($draft as $language => $texts) {
            foreach ($texts as $key => $value) {
                $setting = $this->noticeSettingKey($language, $key);
                $default = self::noticeFormValue($key, I18n::text($language, 'notice.' . $key));
                if ($value === '' || $value === $default) {
                    $this->store->deleteGlobalSetting($setting);
                } else {
                    $this->store->setGlobalSetting($setting, $value);
                }
            }
        }
        $stationId = (int) ($post['station_id'] ?? 0);
        return Response::redirect($this->localUrl('/benachrichtigung?gespeichert=1' . ($stationId > 0 ? '&station_id=' . $stationId : '')));
    }

    /** @return array<string, array<string, string>> */
    private function noticeTextFormValues(): array
    {
        $values = [];
        foreach (array_keys(I18n::languages()) as $language) {
            foreach (self::NOTICE_TEXT_KEYS as $key) {
                $values[$language][$key] = self::noticeFormValue($key, $this->noticeTextTemplate($language, $key));
            }
        }
        return $values;
    }

    /** @param array<string, array<string, string>> $draft */
    private function noticeTextProblem(array $draft): ?string
    {
        foreach ($draft as $texts) {
            foreach (self::NOTICE_TEXT_KEYS as $key) {
                $value = $texts[$key] ?? '';
                if ($value === '') {
                    continue;
                }
                $limit = self::NOTICE_TEXT_LIMITS[$key];
                $length = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
                if ($length > $limit) {
                    return I18n::t('notices.error_long', $limit);
                }
                $wrong = $key === 'mail_subject'
                    ? str_contains($value, '%s')
                    : MailTemplates::noticePlaceholderCount($value) !== 1;
                if ($wrong) {
                    return I18n::t('notices.error_placeholder');
                }
            }
        }
        return null;
    }

    private function noticeTextTemplate(string $language, string $key): string
    {
        $custom = $this->store->getGlobalSetting($this->noticeSettingKey($language, $key));
        if (is_string($custom) && trim($custom) !== '') {
            return $custom;
        }
        return I18n::text($language, 'notice.' . $key);
    }

    private function noticeSettingKey(string $language, string $key): string
    {
        return 'notice_text_' . $language . '_' . $key;
    }

    private function inboxAdminPage(array $query): Response
    {
        if (!$this->isAdmin()) {
            return $this->accessDenied(I18n::t('msg.admin_only'), 403);
        }
        $configured = $this->config->inboxConfigured();
        $usage = null;
        $usageFailed = false;
        $folders = $this->inboxFolders();
        if ($configured) {
            $imap = new ImapClient($this->config, 8);
            try {
                $imap->connect();
                $usage = ['quota' => $imap->quota($this->config->inboxFolder), 'folders' => [], 'count' => 0, 'bytes' => 0];
                foreach ($folders as $role => [$folder, $days]) {
                    $measured = $imap->folderUsage($folder);
                    $folder = $folders[$role][0] = $imap->actualFolder($folder);
                    $usage['folders'][] = ['role' => $role, 'name' => $folder, 'days' => $days, 'usage' => $measured];
                    $usage['count'] += $measured['count'] ?? 0;
                    $usage['bytes'] += $measured['bytes'] ?? 0;
                }
            } catch (ImapError) {
                $usage = null;
                $usageFailed = true;
            } finally {
                $imap->close();
            }
        }
        $state = (string) ($query['gespeichert'] ?? '');
        return Response::html($this->render('inbox_admin', [
            'station_id' => (int) ($query['station_id'] ?? 0),
            'configured' => $configured,
            'active' => $this->inboxActive(),
            'reply_addr' => $this->config->inboxReplyAddr,
            'folders' => $folders,
            'usage' => $usage,
            'usage_failed' => $usageFailed,
            'notice' => match ($state) {
                '1' => I18n::t('inbox.saved_on'),
                '0' => I18n::t('inbox.saved_off'),
                default => null,
            },
        ]));
    }

    /** @return array<string, array{0:string,1:int}> */
    private function inboxFolders(): array
    {
        return [
            'inbox' => [$this->config->inboxFolder, 0],
            'processed' => [$this->config->inboxProcessedFolder, $this->config->inboxProcessedRetentionDays],
            'review' => [$this->config->inboxReviewFolder, $this->config->inboxReviewRetentionDays],
        ];
    }

    private function switchInbox(array $post): Response
    {
        if (!$this->isAdmin()) {
            return $this->accessDenied(I18n::t('msg.admin_only'), 403);
        }
        if (!$this->config->inboxConfigured()) {
            return Response::redirect($this->localUrl('/posteingang'));
        }
        $value = ($post['enabled'] ?? '') === '1' ? '1' : '0';
        $this->store->setGlobalSetting(self::SETTING_INBOX_ENABLED, $value);
        $stationId = (int) ($post['station_id'] ?? 0);
        return Response::redirect($this->localUrl('/posteingang?gespeichert=' . $value . ($stationId > 0 ? '&station_id=' . $stationId : '')));
    }

    /**
     * One background run over the reply mailbox. Never answers a mail and deletes only expired mail
     * from the target folders.
     *
     * @return array{accepted:int,review:int,ignored:int,repeated:int,confirmed:int,pending:int,deleted:int,incomplete:bool,cleanup:list<string>}
     */
    public function processInbox(float $budgetSeconds = 120.0, ?int $now = null): array
    {
        if (!$this->inboxActive()) {
            throw new \RuntimeException($this->config->inboxProblem() ?? 'Posteingang ist ausgeschaltet');
        }
        I18n::boot($this->config->language);
        $deadline = microtime(true) + $budgetSeconds;
        $stats = ['accepted' => 0, 'review' => 0, 'ignored' => 0, 'repeated' => 0, 'confirmed' => 0, 'pending' => 0, 'deleted' => 0, 'incomplete' => false, 'cleanup' => []];
        $failedAccounts = [];
        foreach ($this->store->pendingInboxConfirmations() as $pending) {
            if (microtime(true) > $deadline) {
                $stats['incomplete'] = true;
                break;
            }
            $this->settleInboxConfirmation((int) $pending['id'], (string) $pending['send_token'], (int) $pending['account_id'], $stats, $failedAccounts);
        }

        $limit = $this->config->inboxMaxMessageMb * 1024 * 1024;
        $imap = new ImapClient($this->config);
        $imap->connect();
        try {
            $imap->ensureFolder($this->config->inboxProcessedFolder);
            $imap->ensureFolder($this->config->inboxReviewFolder);
            $imap->select($this->config->inboxFolder);
            $handled = 0;
            foreach ($imap->search($this->config->inboxSince) as $uid) {
                if ($handled >= $this->config->inboxMaxPerRun || microtime(true) > $deadline) {
                    $stats['incomplete'] = true;
                    break;
                }
                $size = $imap->size($uid);
                if ($size === null) {
                    continue;
                }
                $oversized = $size > $limit;
                $raw = $imap->fetch($uid, $limit, $oversized);
                if ($raw === null) {
                    continue;
                }
                $handled++;
                $key = hash('sha256', ($oversized ? 'oversized:' . $size . ':' : '') . $raw);
                $known = $this->store->inboxMessage($key);
                if ($known !== null) {
                    $stats['repeated']++;
                    $target = (string) $known['target'];
                } else {
                    [$outcome, $target, $confirm] = $this->handleInboxMail($key, MimeMessage::parse($raw), $oversized);
                    $stats[$outcome]++;
                    if ($confirm !== null) {
                        $this->settleInboxConfirmation($confirm[0], $confirm[1], $confirm[2], $stats, $failedAccounts);
                    }
                }
                $imap->move($uid, $target === 'processed' ? $this->config->inboxProcessedFolder : $this->config->inboxReviewFolder);
            }
            $this->cleanUpInbox($imap, $now ?? time(), $stats);
        } finally {
            $imap->close();
            $this->deactivateAccount();
        }
        return $stats;
    }

    private function cleanUpInbox(ImapClient $imap, int $now, array &$stats): void
    {
        foreach ($this->inboxFolders() as $role => [$folder, $days]) {
            if ($role === 'inbox' || $days <= 0) {
                continue;
            }
            $folder = $imap->actualFolder($folder);
            try {
                if (!$imap->canDelete()) {
                    $stats['cleanup'][] = "Aufräumen in {$folder} übersprungen: Server kann kein UIDPLUS";
                    continue;
                }
                $validity = $imap->select($folder)['validity'];
                if ($validity === '') {
                    $stats['cleanup'][] = "Aufräumen in {$folder} übersprungen: Server meldet keine UIDVALIDITY";
                    continue;
                }
                $scope = hash('sha256', implode("\n", [$this->config->inboxHost, $this->config->inboxUsername, $folder, $validity]));
                $expired = $this->store->expiredInboxUids($scope, $imap->search(), $now, $now - $days * 86400);
                foreach (array_chunk($expired, 100) as $chunk) {
                    $imap->delete($chunk);
                    $this->store->forgetInboxUids($scope, $chunk);
                    $stats['deleted'] += count($chunk);
                    $stats['cleanup'][] = count($chunk) . " Mails aus {$folder} gelöscht (älter als {$days} Tage)";
                }
            } catch (ImapError $exc) {
                $stats['cleanup'][] = "Aufräumen in {$folder} fehlgeschlagen: " . $exc->getMessage();
                return;
            }
        }
    }

    /** @return array{0:string,1:string,2:?array{0:int,1:string,2:int}} */
    private function handleInboxMail(string $key, MimeMessage $mail, bool $oversized): array
    {
        if (InboxMail::isAutomatic($mail)) {
            $this->store->recordInboxMessage($key, Store::GLOBAL_ACCOUNT_ID, '', 'ignored', 'processed');
            return ['ignored', 'processed', null];
        }
        [$tokens, $ambiguous] = InboxMail::match($mail, $this->store, $this->config);
        $records = [];
        foreach ($tokens as $token) {
            $record = $this->activeSendByToken($token);
            if ($record !== null) {
                $records[] = $record;
            }
        }
        if ($records === []) {
            $this->store->recordInboxMessage($key, Store::GLOBAL_ACCOUNT_ID, '', 'unmatched', 'review');
            return ['review', 'review', null];
        }
        $record = $records[0];
        $token = (string) $record['token'];
        $account = (int) $record['account_id'];
        $review = function (string $reason, int|string ...$args) use ($key, $record, $token, $account): array {
            $this->store->transaction(function () use ($key, $record, $token, $account, $reason, $args): void {
                $this->store->recordInboxMessage($key, $account, $token, $reason, 'review');
                $this->store->useAccount($account);
                $this->logForRecord($record, Store::EVENT_MAIL_REVIEW, InboxMail::logDetail($reason, ...$args));
            });
            return ['review', 'review', null];
        };
        if ($ambiguous) {
            if (count(array_unique(array_column($records, 'account_id'))) > 1) {
                $this->store->recordInboxMessage($key, Store::GLOBAL_ACCOUNT_ID, '', 'ambiguous', 'review');
                return ['review', 'review', null];
            }
            return $review('ambiguous');
        }
        if ($oversized) {
            return $review('mail_too_large', $this->config->inboxMaxMessageMb);
        }
        if ($mail->truncated) {
            return $review('unreadable');
        }
        $ownName = (string) ($record['card_name'] ?? '');
        $ownPath = $this->store->cardDir . '/' . $ownName;
        $ownCard = $ownName !== '' && is_file($ownPath) ? $this->store->cardBytes($ownName) : '';
        $pick = InboxMail::pickCard($mail, $ownCard, $ownName);
        if ($pick['image'] === null) {
            return $pick['problem'] === 'format' ? $review('format', $pick['format']) : $review($pick['problem']);
        }
        $image = $pick['image'];
        try {
            $this->validateUpload($image['type'], $image['data']);
        } catch (\RuntimeException) {
            return $review('invalid');
        }
        if (!empty($record['upload_name'])) {
            $existing = $this->store->uploadPath((string) $record['upload_name']);
            if (is_file($existing) && file_get_contents($existing) === $image['data']) {
                $this->store->recordInboxMessage($key, $account, $token, 'duplicate', 'processed');
                return ['ignored', 'processed', null];
            }
            return $review('exists');
        }
        $needsConfirm = empty($record['confirmed_at']);
        $id = $this->store->transaction(function () use ($key, $record, $token, $account, $image, $pick, $needsConfirm): ?int {
            if (!$this->store->saveUploadIfMissing($token, 'mail-' . substr($key, 0, 12) . '.' . $image['ext'], $image['data'])) {
                return null;
            }
            $this->store->useAccount($account);
            $this->logForRecord($record, Store::EVENT_REPLY_RECEIVED, $pick['count'] > 1
                ? InboxMail::logDetail('received_largest', $pick['count'])
                : InboxMail::logDetail('received'));
            return $this->store->recordInboxMessage($key, $account, $token, 'accepted', 'processed', $needsConfirm);
        });
        if ($id === null) {
            return $review('exists');
        }
        $this->notifyAccount($account, Store::NOTICE_RECEIVED, (string) ($record['callsign'] ?? ''));
        return ['accepted', 'processed', $needsConfirm ? [$id, $token, $account] : null];
    }

    private function settleInboxConfirmation(int $id, string $token, int $account, array &$stats, array &$failedAccounts): void
    {
        if (isset($failedAccounts[$account])) {
            $stats['pending']++;
            return;
        }
        $record = $this->activeSendByToken($token);
        if ($record === null || !empty($record['confirmed_at'])) {
            $this->store->finishInboxConfirmation($id, true);
            return;
        }
        $received = strtotime((string) ($record['uploaded_at'] ?? '')) ?: time();
        try {
            $this->confirmInWavelog($record, date('Y-m-d', $received));
            $this->store->finishInboxConfirmation($id, true);
            $stats['confirmed']++;
        } catch (\Throwable) {
            $failedAccounts[$account] = true;
            $this->store->finishInboxConfirmation($id, false);
            $stats['pending']++;
        }
    }

    /** Looks the send up across all accounts and continues as its owner: protocol entries and Wavelog updates use the owner's token. */
    private function activeSendByToken(string $token): ?array
    {
        $record = $this->store->getByToken($token);
        if ($record === null) {
            return null;
        }
        $status = (string) ($record['status'] ?? Store::STATUS_SENT);
        if ($status === Store::STATUS_FAILED || $status === Store::STATUS_PENDING || $status === Store::STATUS_CANCELLED) {
            return null;
        }
        $owner = (int) ($record['account_id'] ?? Store::LEGACY_ACCOUNT_ID);
        $this->activateAccount($owner, $this->auth === null && $owner === Store::LEGACY_ACCOUNT_ID);
        return $record;
    }

    private static function sendIsTnx(array $record): bool
    {
        return !empty($record['tnx_qsl']);
    }

    private function recordCardIsPortrait(array $record): bool
    {
        if (empty($record['card_name'])) {
            return false;
        }
        $path = $this->store->cardDir . '/' . (string) $record['card_name'];
        return is_file($path) && Cards::isPortrait($path);
    }

    /** @return array<string, string> */
    private static function wavelogSendPatch(array $fields, ?string $today = null): array
    {
        $pseQsl = !empty($fields['pse_qsl']);
        $tnxQsl = !empty($fields['tnx_qsl']);
        if ($pseQsl && !$tnxQsl) {
            return ['qsl_sent' => 'R'];
        }
        return [
            'qsl_sent' => 'Y',
            'qsl_sent_via' => 'E',
            'qslsdate' => $today ?? date('Y-m-d'),
        ];
    }

    private function handbookPage(array $query): Response
    {
        return Response::html($this->render('handbook', [
            'station_id' => (int) ($query['station_id'] ?? 0),
        ]));
    }

    private function protocolPage(array $query): Response
    {
        $stationId = (int) ($query['station_id'] ?? 0);
        $rawEvent = trim((string) ($query['event'] ?? ''));
        $eventFilter = in_array($rawEvent, Store::EVENT_TYPES, true) ? $rawEvent : '';
        $perPage = $this->resolvePerPage($query, self::SETTING_PROTOCOL_PER_PAGE);
        $requestedPage = (int) ($query['page'] ?? 1);
        $counts = $this->store->countEventLogsByType();
        $totalItems = $eventFilter !== '' ? (int) ($counts[$eventFilter] ?? 0) : (int) $counts['total'];
        $totalPages = max(1, (int) ceil($totalItems / $perPage));
        $page = min(max(1, $requestedPage), $totalPages);
        $offset = ($page - 1) * $perPage;
        $records = $this->store->listEventLogPage($eventFilter !== '' ? $eventFilter : null, $perPage, $offset);
        $entries = [];
        foreach ($records as $record) {
            $meta = self::eventLogMeta($record['event_type']);
            $entries[] = [
                'id' => $record['id'],
                'event_type' => $record['event_type'],
                'event_label' => $meta['label'],
                'badge_class' => $meta['badge_class'],
                'qso_id' => $record['qso_id'],
                'station_id' => $record['station_id'],
                'callsign' => $record['callsign'],
                'qso' => $record['qso'],
                'qso_summary' => $record['qso_summary'],
                'detail' => InboxMail::translateDetail($record['detail']),
                'created_at' => $record['created_at'],
                'created_at_utc' => self::formatUtcTimestamp($record['created_at']),
            ];
        }
        $shown = count($entries);
        return Response::html($this->render('protocol', [
            'station_id' => $stationId,
            'event_filter' => $eventFilter,
            'counts' => $counts,
            'show_mail_review' => $this->inboxActive() || $counts[Store::EVENT_MAIL_REVIEW] > 0 || $eventFilter === Store::EVENT_MAIL_REVIEW,
            'entries' => $entries,
            'page' => $page,
            'per_page' => $perPage,
            'total_items' => $totalItems,
            'total_pages' => $totalPages,
            'page_start' => $shown > 0 ? $offset + 1 : 0,
            'page_end' => $shown > 0 ? $offset + $shown : 0,
            'allowed_page_sizes' => self::ALLOWED_PAGE_SIZES,
        ]));
    }

    /** @return array{label:string,badge_class:string} */
    private static function eventLogMeta(string $eventType): array
    {
        return match ($eventType) {
            Store::EVENT_CARD_SENT => ['label' => I18n::t('protocol.event_sent'), 'badge_class' => 'log-badge-sent'],
            Store::EVENT_REPLY_RECEIVED => ['label' => I18n::t('protocol.event_reply'), 'badge_class' => 'log-badge-reply'],
            Store::EVENT_WAVELOG_CONFIRMED => ['label' => I18n::t('protocol.event_wavelog'), 'badge_class' => 'log-badge-wavelog'],
            Store::EVENT_MAIL_REVIEW => ['label' => I18n::t('protocol.event_mail_review'), 'badge_class' => 'log-badge-review'],
            default => ['label' => $eventType, 'badge_class' => ''],
        };
    }

    private static function formatUtcTimestamp(string $iso): string
    {
        $clean = trim($iso);
        if ($clean === '') {
            return '';
        }
        try {
            $dt = (new \DateTimeImmutable($clean))->setTimezone(new \DateTimeZone('UTC'));
            return $dt->format('Y-m-d H:i:s') . ' UTC';
        } catch (\Throwable) {
            return $clean;
        }
    }

    private static function qsoSummaryFromRecord(array $record): string
    {
        $qso = json_decode((string) ($record['qso_json'] ?? ''), true);
        return is_array($qso) ? self::qsoSummaryFromArray($qso) : '';
    }

    private static function qsoSummaryFromArray(array $qso): string
    {
        [$qsoDate, $qsoTime] = Mapping::parseQsoDatetime($qso['qso_date'] ?? '');
        $mode = strtoupper(Mapping::text($qso['submode'] ?? '') ?: Mapping::text($qso['mode'] ?? ''));
        $bandMhz = Mapping::formatBandMhz($qso['freq'] ?? '', $qso['band'] ?? '');
        $parts = [];
        if ($qsoDate !== '') {
            $parts[] = $qsoDate . ($qsoTime !== '' ? ' ' . $qsoTime . ' UTC' : '');
        }
        if ($bandMhz !== '') {
            $parts[] = is_numeric($bandMhz) ? ($bandMhz . ' MHz') : $bandMhz;
        }
        if ($mode !== '') {
            $parts[] = $mode;
        }
        return implode(' · ', $parts);
    }

    private function receivedCardsPage(array $query): Response
    {
        $stationId = (int) ($query['station_id'] ?? 0);
        $notice = isset($query['notice']) ? (string) $query['notice'] : null;
        $error = isset($query['error']) ? (string) $query['error'] : null;
        $hideUploaded = $this->resolveHideWavelogUploadedFilter($query);
        $perPage = $this->resolvePerPage($query, self::SETTING_RECEIVED_PER_PAGE);
        $requestedPage = (int) ($query['page'] ?? 1);
        $records = $this->store->listUploadedCards();
        $allCards = [];
        $openCount = 0;
        $hiddenUploadedCount = 0;
        foreach ($records as $record) {
            $uploadName = (string) ($record['upload_name'] ?? '');
            if ($uploadName === '') {
                continue;
            }
            $path = $this->store->uploadPath($uploadName);
            $suffix = strtolower(pathinfo($uploadName, PATHINFO_EXTENSION));
            $qso = json_decode((string) ($record['qso_json'] ?? ''), true);
            $qso = is_array($qso) ? $qso : [];
            [$qsoDate, $qsoTime] = Mapping::parseQsoDatetime($qso['qso_date'] ?? '');
            $mode = strtoupper(Mapping::text($qso['submode'] ?? '') ?: Mapping::text($qso['mode'] ?? ''));
            $bandMhz = Mapping::formatBandMhz($qso['freq'] ?? '', $qso['band'] ?? '');
            $uploadedAt = (string) ($record['uploaded_at'] ?? '');
            $uploadedDate = strlen($uploadedAt) >= 10 ? substr($uploadedAt, 0, 10) : $uploadedAt;
            $wavelogUploaded = !empty($record['wavelog_uploaded_at']);
            if (!$wavelogUploaded) {
                $openCount++;
            }
            $cardCall = (string) ($record['callsign'] ?? '');
            $cardLock = $this->store->callsignLock($cardCall);
            $allCards[] = [
                'token' => (string) ($record['token'] ?? ''),
                'qso_id' => (int) ($record['qso_id'] ?? 0),
                'station_id' => (int) ($record['station_id'] ?? 0),
                'callsign' => $cardCall,
                'email' => (string) ($record['email'] ?? ''),
                'email_locked' => $cardLock !== null && $cardLock['locked'],
                'qso' => $qso,
                'first_name' => (string) ($record['first_name'] ?? ''),
                'last_name' => (string) ($record['last_name'] ?? ''),
                'qso_date' => $qsoDate,
                'qso_time' => $qsoTime,
                'band_mhz' => $bandMhz,
                'mode' => $mode,
                'uploaded_at' => $uploadedAt,
                'uploaded_date' => $uploadedDate,
                'upload_name' => $uploadName,
                'file_exists' => is_file($path),
                'download_filename' => self::uploadDownloadFilename($record, $suffix),
                'wavelog_uploaded' => $wavelogUploaded,
                'wavelog_uploaded_at' => (string) ($record['wavelog_uploaded_at'] ?? ''),
            ];
        }
        $visibleCards = $allCards;
        if ($hideUploaded) {
            $filtered = array_values(array_filter(
                $allCards,
                static fn(array $card): bool => empty($card['wavelog_uploaded'])
            ));
            $hiddenUploadedCount = count($allCards) - count($filtered);
            $visibleCards = $filtered;
        }
        $paged = self::paginateItems($visibleCards, $requestedPage, $perPage);
        return Response::html($this->render('received_cards', [
            'station_id' => $stationId,
            'cards' => $paged['items'],
            'total_cards_count' => count($allCards),
            'open_count' => $openCount,
            'hide_wavelog_uploaded' => $hideUploaded,
            'hidden_uploaded_count' => $hiddenUploadedCount,
            'page' => $paged['page'],
            'per_page' => $paged['per_page'],
            'total_items' => $paged['total_items'],
            'total_pages' => $paged['total_pages'],
            'page_start' => $paged['start_item'],
            'page_end' => $paged['end_item'],
            'allowed_page_sizes' => self::ALLOWED_PAGE_SIZES,
            'notice' => $notice,
            'error' => $error,
        ]));
    }

    private function receivedCardsBulkAction(array $post): Response
    {
        $action = trim((string) ($post['action'] ?? ''));
        $stationId = (int) ($post['station_id'] ?? 0);
        $page = max(1, (int) ($post['page'] ?? 1));
        $rawTokens = $post['token'] ?? [];
        if (!is_array($rawTokens)) {
            $rawTokens = [$rawTokens];
        }
        $tokens = [];
        foreach ($rawTokens as $item) {
            $clean = trim((string) $item);
            if ($clean !== '') {
                $tokens[$clean] = true;
            }
        }
        $tokens = array_keys($tokens);

        $redirectParams = [];
        if ($stationId > 0) {
            $redirectParams['station_id'] = (string) $stationId;
        }
        if ($page > 1) {
            $redirectParams['page'] = (string) $page;
        }

        if ($tokens === []) {
            $redirectParams['error'] = I18n::t('msg.no_cards');
            return Response::redirect($this->localUrl('/erhaltene-karten?' . http_build_query($redirectParams)));
        }

        if ($action === 'download') {
            $entries = [];
            $usedNames = [];
            foreach ($tokens as $token) {
                $record = $this->store->getOwnByToken($token);
                if ($record === null || empty($record['upload_name'])) {
                    continue;
                }
                $path = $this->store->uploadPath((string) $record['upload_name']);
                if (!is_file($path)) {
                    continue;
                }
                $suffix = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $baseFilename = self::uploadDownloadFilename($record, $suffix);
                $uniqueName = self::uniqueArchiveFilename($baseFilename, $usedNames);
                $entries[] = [
                    'name' => $uniqueName,
                    'content' => (string) file_get_contents($path),
                ];
            }
            if ($entries === []) {
                $redirectParams['error'] = I18n::t('msg.no_download');
                return Response::redirect($this->localUrl('/erhaltene-karten?' . http_build_query($redirectParams)));
            }
            $zipBytes = ZipBuilder::build($entries);
            $zipName = 'qsl-erhaltene-karten-' . date('Y-m-d') . '.zip';
            return new Response(200, $zipBytes, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => 'attachment; filename="' . $zipName . '"',
            ]);
        }

        if ($action === 'mark_uploaded') {
            $updated = 0;
            foreach ($tokens as $token) {
                if ($this->store->setWavelogUploaded($token, true)) {
                    $updated++;
                }
            }
            if ($updated > 0) {
                $redirectParams['notice'] = I18n::t('msg.marked_uploaded', $updated);
            } else {
                $redirectParams['error'] = I18n::t('msg.no_valid_cards');
            }
            return Response::redirect($this->localUrl('/erhaltene-karten?' . http_build_query($redirectParams)));
        }

        $redirectParams['error'] = I18n::t('msg.unknown_bulk');
        return Response::redirect($this->localUrl('/erhaltene-karten?' . http_build_query($redirectParams)));
    }

    /** @param array<string, int> $usedNames */
    private static function uniqueArchiveFilename(string $filename, array &$usedNames): string
    {
        $key = strtolower($filename);
        if (!isset($usedNames[$key])) {
            $usedNames[$key] = 1;
            return $filename;
        }
        $dot = strrpos($filename, '.');
        $stem = $dot !== false ? substr($filename, 0, $dot) : $filename;
        $ext = $dot !== false ? substr($filename, $dot) : '';
        $counter = $usedNames[$key] + 1;
        while (isset($usedNames[strtolower($stem . '-' . $counter . $ext)])) {
            $counter++;
        }
        $candidate = $stem . '-' . $counter . $ext;
        $usedNames[$key] = $counter;
        $usedNames[strtolower($candidate)] = 1;
        return $candidate;
    }

    private function updateReceivedCardStatus(array $post): Response
    {
        $token = trim((string) ($post['token'] ?? ''));
        $uploaded = self::toBool($post['wavelog_uploaded'] ?? false);
        $stationId = (int) ($post['station_id'] ?? 0);
        $ajax = self::toBool($post['ajax'] ?? false);
        $updated = $token !== '' && $this->store->setWavelogUploaded($token, $uploaded);
        if ($ajax) {
            if (!$updated) {
                return Response::bytes(
                    json_encode(['ok' => false, 'error' => I18n::t('msg.card_missing')], JSON_THROW_ON_ERROR),
                    'application/json; charset=UTF-8',
                    404
                );
            }
            return Response::bytes(
                json_encode(['ok' => true, 'token' => $token, 'wavelog_uploaded' => $uploaded], JSON_THROW_ON_ERROR),
                'application/json; charset=UTF-8'
            );
        }
        $params = [];
        if ($stationId > 0) {
            $params['station_id'] = (string) $stationId;
        }
        if ($updated) {
            $params['notice'] = I18n::t('msg.status_saved');
        } else {
            $params['error'] = I18n::t('msg.card_missing');
        }
        return Response::redirect($this->localUrl('/erhaltene-karten?' . http_build_query($params)));
    }

    private static function uploadDownloadFilename(array $record, string $suffix): string
    {
        $call = strtoupper(trim((string) ($record['callsign'] ?? '')));
        $safeCall = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $call), '_');
        $qso = json_decode((string) ($record['qso_json'] ?? ''), true);
        $date = '';
        if (is_array($qso) && !empty($qso['qso_date'])) {
            [$date] = Mapping::parseQsoDatetime($qso['qso_date']);
        }
        if ($date === '') {
            $uploadedAt = (string) ($record['uploaded_at'] ?? '');
            $date = strlen($uploadedAt) >= 10 ? substr($uploadedAt, 0, 10) : '';
        }
        $safeDate = trim((string) preg_replace('/[^0-9-]+/', '', $date), '-');
        $ext = (string) preg_replace('/[^a-z0-9]+/', '', strtolower($suffix));
        if ($ext === '') {
            $ext = 'png';
        }
        $parts = ['qsl'];
        if ($safeCall !== '') {
            $parts[] = $safeCall;
        }
        if ($safeDate !== '') {
            $parts[] = $safeDate;
        }
        return implode('-', $parts) . '.' . $ext;
    }

    private function showUpload(string $token, bool $download = false): Response
    {
        $record = $this->store->getByToken($token);
        if ($record === null || empty($record['upload_name'])) {
            return new Response(404, '');
        }
        $path = $this->store->uploadPath((string) $record['upload_name']);
        if (!is_file($path)) {
            return new Response(404, '');
        }
        $suffix = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $media = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
        ];
        $headers = ['Content-Type' => $media[$suffix] ?? 'application/octet-stream'];
        if ($download) {
            $headers['Content-Disposition'] = 'attachment; filename="' . self::uploadDownloadFilename($record, $suffix) . '"';
        }
        return new Response(200, (string) file_get_contents($path), $headers);
    }

    private function requireWavelog(): WavelogApi
    {
        if ($this->wavelog === null) {
            throw new WavelogError(match ($this->tokenProblem) {
                'missing' => I18n::t($this->adminCanToggleSync() ? 'msg.token_missing_admin' : 'msg.token_missing'),
                'invalid' => I18n::t('wavelog.revoked'),
                'undecryptable' => I18n::t('msg.token_unreadable'),
                default => I18n::t('msg.wavelog_unconfigured'),
            });
        }
        return $this->wavelog;
    }

    /**
     * Scopes the store and the Wavelog client to one account. Mode "off" keeps the old single-operator
     * behaviour: legacy account with the token from config.toml.
     */
    private function activateAccount(int $accountId, bool $useConfigToken = false): void
    {
        $this->store->useAccount($accountId);
        $this->account = $this->store->getAccount($accountId);
        $this->wavelogNameLookups = [];
        $this->wavelog = null;
        $this->tokenProblem = 'unconfigured';
        if ($useConfigToken || $this->account === null) {
            $this->wavelog = $this->appTokenConfigured ? $this->appWavelog : null;
            return;
        }
        if ($this->account['has_token']) {
            if ($this->account['token_invalid']) {
                $this->tokenProblem = 'invalid';
                return;
            }
            $token = $this->vault()->decrypt((string) $this->account['token_enc']);
            if ($token === null) {
                $this->tokenProblem = 'undecryptable';
                return;
            }
            $inner = ($this->wavelogFactory)($token);
            if ($inner !== null) {
                $this->wavelog = new AccountWavelog($inner, fn() => $this->store->markAccountTokenInvalid($accountId));
            }
            return;
        }
        if ($accountId === Store::LEGACY_ACCOUNT_ID && $this->appTokenConfigured) {
            $this->wavelog = $this->appWavelog;
            return;
        }
        $this->tokenProblem = 'missing';
    }

    /** Public routes start without any account; the confirmation pages switch to the owner of the send. */
    private function deactivateAccount(): void
    {
        $this->store->useAccount(Store::GLOBAL_ACCOUNT_ID);
        $this->account = null;
        $this->wavelog = null;
        $this->tokenProblem = 'unconfigured';
    }

    /**
     * Account behind a login. The former single-operator data goes to the first local user, or in mode
     * "wavelog" to the Wavelog account that owns the token from config.toml (the administrator).
     */
    private function accountIdFor(AuthUser $user): int
    {
        $existing = $this->store->accountIdForIdentity($user->source, $user->ref);
        if ($existing !== null) {
            return $existing;
        }
        $legacyTaken = $this->store->legacyAccountClaimed(LocalUserDirectory::SOURCE)
            || $this->store->legacyAccountClaimed(WavelogUserDirectory::SOURCE);
        $claimsLegacy = !$legacyTaken && match ($user->source) {
            LocalUserDirectory::SOURCE => $user->ref === (string) $this->store->firstUserId(),
            WavelogUserDirectory::SOURCE => $user->isAdmin() && $this->auth?->wavelogDirectory()?->grantedOnly() !== true,
            default => false,
        };
        $accountId = $claimsLegacy ? Store::LEGACY_ACCOUNT_ID : $this->store->createAccount($user->username);
        $this->store->linkIdentity($user->source, $user->ref, $accountId);
        return $this->store->accountIdForIdentity($user->source, $user->ref) ?? $accountId;
    }

    private function vault(): TokenVault
    {
        return $this->vault ??= TokenVault::forDataDir($this->store->dataDir, $this->config->secretKey);
    }

    private function minPasswordLength(): int
    {
        return $this->auth?->minPasswordLength ?? $this->config->minPasswordLength;
    }

    private const ACCOUNT_NOTICES = [
        'passwort-geaendert' => 'Das Passwort wurde geändert. Andere Sitzungen dieses Kontos wurden abgemeldet.',
        'passwort-festgelegt' => 'Das Passwort ist festgelegt. Künftig genügen Rufzeichen und Passwort; andere Sitzungen dieses Kontos wurden abgemeldet.',
        'qth-gespeichert' => 'Das QTH für diese Station wurde gespeichert.',
        'qth-entfernt' => 'Das eigene QTH für diese Station wurde entfernt. Es gilt wieder das QTH aus Wavelog.',
        'token-gespeichert' => 'Der Wavelog-API-Token wurde geprüft und verschlüsselt gespeichert.',
        'sync-aus' => 'Die Synchronisation für dieses Administratorkonto ist ausgeschaltet.',
        'sync-an' => 'Die Synchronisation für dieses Administratorkonto ist wieder eingeschaltet.',
        'email-gespeichert' => 'Die E-Mail-Adresse und die Hinweiswahl wurden gespeichert.',
    ];
    public const MAX_QTH_LENGTH = 80;
    private const ACCOUNT_ERRORS = [
        'aktuelles-passwort' => 'Das aktuelle Passwort ist falsch.',
        'passwortregel' => 'Das neue Passwort muss mindestens %d Zeichen lang sein.',
        'wiederholung' => 'Die beiden neuen Passwörter stimmen nicht überein.',
        'gleich' => 'Das neue Passwort muss sich vom bisherigen unterscheiden.',
        'nicht-verfuegbar' => 'Das Passwort dieses Kontos wird nicht in qsl-mail verwaltet.',
        'token-format' => 'Das ist kein Wavelog-API-v2-Token (Format wl2_…). Der Token wird in Wavelog unter „API-Schlüssel“ angelegt; ältere API-v1-Schlüssel nimmt Wavelog API v2 nicht an.',
        'loeschen-bestaetigen' => 'Bitte das Löschen des Kontos bestätigen.',
        'loeschen-export' => 'Bitte zuerst die Karten exportieren oder bestätigen, dass sie exportiert wurden.',
        'letzter-admin' => 'Der letzte Administrator kann das eigene Konto nicht löschen, sonst bliebe die Benutzerverwaltung gesperrt.',
        'email' => 'Bitte eine gültige E-Mail-Adresse eintragen oder das Feld leer lassen.',
        'hinweiswahl' => 'Bitte wählen, ob und wann Hinweise per E-Mail kommen sollen.',
    ];
    /** Scopes qsl-mail cannot work without: station profiles, QSO list and the QSL status update. */
    public const REQUIRED_TOKEN_SCOPES = ['station:read', 'qso:read', 'qso:write'];
    /** Without these qsl-mail falls back: no Wavelog name lookup, electronic confirmations via the QSO list. */
    public const OPTIONAL_TOKEN_SCOPES = ['lookup:read', 'confirmation:read'];
    private const USERS_NOTICES = [
        'angelegt' => 'Benutzer angelegt. Beim ersten Anmelden muss ein eigenes Passwort festgelegt werden.',
        'rolle' => 'Die Rolle wurde geändert.',
        'aktiviert' => 'Der Benutzer wurde aktiviert.',
        'deaktiviert' => 'Der Benutzer wurde deaktiviert und abgemeldet.',
        'passwort' => 'Das Passwort wurde zurückgesetzt. Laufende Sitzungen wurden beendet; beim nächsten Anmelden muss ein eigenes Passwort festgelegt werden.',
        'geloescht' => 'Der Benutzer wurde gelöscht.',
        'registrierung' => 'Die Registrierung wurde gespeichert.',
    ];
    private const USERS_ERRORS = [
        'benutzername' => 'Der Benutzername muss 2 bis 32 Zeichen lang sein und darf nur Buchstaben, Ziffern, Punkt, Bindestrich und Unterstrich enthalten.',
        'vergeben' => 'Dieser Benutzername ist bereits vergeben.',
        'rolle' => 'Unbekannte Rolle.',
        'passwortregel' => 'Das Passwort muss mindestens %d Zeichen lang sein.',
        'wiederholung' => 'Die beiden Passwörter stimmen nicht überein.',
        'unbekannt' => 'Benutzer nicht gefunden.',
        'selbst' => 'Das eigene Konto kann hier nicht geändert werden. Das eigene Passwort wird unter „Konto“ geändert.',
        'letzter-admin' => 'Der letzte aktive Administrator kann nicht gelöscht, deaktiviert oder herabgestuft werden.',
        'nicht-verfuegbar' => 'Benutzer werden in diesem Anmeldemodus nicht in qsl-mail verwaltet.',
    ];

    /** Returns a response when the request is answered here (login, logout, account pages, denial); null lets routing continue. */
    private function authGate(string $method, string $path, array $query, array $post, array $cookies): ?Response
    {
        $auth = $this->auth;
        if ($auth === null) {
            return null;
        }
        $cookie = $cookies[Auth::SESSION_COOKIE] ?? null;
        $this->session = $auth->sessionFromCookie(is_string($cookie) ? $cookie : null, $this->requestCountsAsActivity($method));
        $this->idleLogout = $auth->endedForInactivity;
        if ($path === '/anmelden') {
            if ($method === 'POST') {
                return $this->loginSubmit($post, $cookies);
            }
            if ($this->session !== null) {
                return Response::redirect($this->basePath . self::safeReturnPath((string) ($query['weiter'] ?? '')));
            }
            $page = $this->loginPage($query);
            return $this->idleLogout
                ? $page->withCookie(Auth::cookieHeader(Auth::SESSION_COOKIE, '', $this->cookiePath(), 0))
                : $page;
        }
        if ($path === '/passwort-vergessen') {
            return $method === 'POST' ? $this->forgotSubmit($post, $cookies) : $this->forgotPage();
        }
        if ($path === '/passwort-neu') {
            return $method === 'POST' ? $this->resetSubmit($post, $cookies) : $this->resetPage($query);
        }
        if ($path === '/registrieren') {
            if ($method === 'POST') {
                return $this->registerSubmit($post, $cookies);
            }
            if ($this->session !== null) {
                return Response::redirect($this->basePath . '/');
            }
            return $this->registerPage();
        }
        if ($this->session === null) {
            if (self::isCallsignApi($method, $path)) {
                $denied = $this->callsignApiDenied(I18n::t('msg.login_required'), 401);
                return $this->idleLogout
                    ? $denied->withCookie(Auth::cookieHeader(Auth::SESSION_COOKIE, '', $this->cookiePath(), 0))
                    : $denied;
            }
            if ($this->idleLogout) {
                $target = $path . ($query !== [] ? '?' . http_build_query($query) : '');
                $login = '/anmelden?inaktiv=1' . ($method === 'GET' && $target !== '/' ? '&weiter=' . rawurlencode($target) : '');
                return Response::redirect($this->basePath . $login)
                    ->withCookie(Auth::cookieHeader(Auth::SESSION_COOKIE, '', $this->cookiePath(), 0));
            }
            if ($method === 'GET') {
                $target = $path . ($query !== [] ? '?' . http_build_query($query) : '');
                return Response::redirect($this->basePath . '/anmelden' . ($target !== '/' ? '?weiter=' . rawurlencode($target) : ''));
            }
            return $this->accessDenied(I18n::t('msg.login_required'), 403);
        }
        if ($method === 'POST' && $this->postTooLarge && self::isBackupPath($path) && $this->session->user->isAdmin()) {
            $this->activateAccount($this->accountIdFor($this->session->user));
            return $this->backupPage(0, null, '', null, I18n::t('backup.error.too_large'), 413);
        }
        if ($method === 'POST' && !hash_equals($this->session->csrfToken, (string) ($post['csrf_token'] ?? ''))) {
            if (self::isCallsignApi($method, $path)) {
                return $this->callsignApiDenied(I18n::t('msg.csrf'), 403);
            }
            return $this->accessDenied(I18n::t('msg.csrf'), 403);
        }
        $user = $this->session->user;
        $this->activateAccount($this->accountIdFor($user));
        if ($method === 'POST' && $path === '/abmelden') {
            return $this->logout();
        }
        if ($user->mustChangePassword && $path !== '/konto' && $path !== '/konto/passwort') {
            if (self::isCallsignApi($method, $path)) {
                return $this->callsignApiDenied(I18n::t('msg.password_first'), 403);
            }
            return $method === 'GET'
                ? Response::redirect($this->basePath . '/konto')
                : $this->accessDenied(I18n::t('msg.password_first'), 403);
        }
        if ($path === '/konto' && $method === 'GET') {
            return $this->accountPage($query);
        }
        if ($path === '/konto/passwort' && $method === 'POST') {
            return $this->changeOwnPassword($post);
        }
        if ($path === '/konto/email' && $method === 'POST') {
            return $this->saveOwnEmail($post);
        }
        if ($path === '/konto/qth' && $method === 'POST') {
            return $this->saveOwnQth($query, $post);
        }
        if ($path === '/konto/token' && $method === 'POST') {
            return $this->saveOwnToken($post);
        }
        if ($path === '/konto/token/pruefen' && $method === 'POST') {
            return $this->checkOwnToken($query);
        }
        if ($path === '/konto/sync' && $method === 'POST') {
            return $this->saveOwnSync($post);
        }
        if ($path === '/konto/export' && $method === 'GET') {
            return $this->exportOwnCards();
        }
        if ($path === '/konto/loeschen' && $method === 'POST') {
            return $this->deleteOwnAccount($post);
        }
        if ($path === '/benutzer' || str_starts_with($path, '/benutzer/')) {
            if (!$user->isAdmin()) {
                return $this->accessDenied(I18n::t('msg.admin_only'), 403);
            }
            if ($path === '/benutzer' && $method === 'GET') {
                return $this->usersPage($query);
            }
            if ($method === 'POST') {
                return $this->usersAction(substr($path, strlen('/benutzer/')), $post);
            }
        }
        return null;
    }

    /** Only app-internal paths, so the login form cannot be abused as an open redirect. */
    public static function safeReturnPath(string $target): string
    {
        $target = trim($target);
        if (
            $target === ''
            || !str_starts_with($target, '/')
            || str_starts_with($target, '//')
            || strlen($target) > 1000
            || preg_match('/[\\\\\x00-\x1F\x7F]/', $target) === 1
            || preg_match('#^/(anmelden|abmelden)(\?|/|$)#', $target) === 1
        ) {
            return '/';
        }
        return $target;
    }

    private function cookiePath(): string
    {
        return $this->basePath !== '' ? $this->basePath : '/';
    }

    private function loginPage(array $query, ?string $error = null, int $status = 200, string $username = ''): Response
    {
        $auth = $this->auth;
        $directory = $auth?->directory();
        $token = Auth::randomToken();
        $response = Response::html($this->render('login', [
            'error' => $error,
            'notice' => isset($query['abgemeldet']) ? I18n::t('msg.logged_out') : ((isset($query['inaktiv']) || $this->idleLogout) ? I18n::t('msg.idle_logout') : (isset($query['wiederhergestellt']) ? I18n::t('backup.restored_login') : (isset($query['registriert']) ? I18n::t('msg.registered') : (isset($query['zurueckgesetzt']) ? I18n::t('reset.done') : null)))),
            'login_csrf' => $token,
            'weiter' => self::safeReturnPath((string) ($query['weiter'] ?? '')),
            'login_available' => $directory !== null,
            'auth_mode' => $auth?->mode ?? Auth::MODE_OFF,
            'needs_first_admin' => $directory instanceof LocalUserDirectory && $this->store->countUsers() === 0,
            'registration_open' => $this->registrationOpen(),
            'min_length' => $this->minPasswordLength(),
            'username' => $username,
            'remember' => ($query['remember'] ?? '') === '1',
            'remember_days' => intdiv(Auth::REMEMBER_LIFETIME, 86400),
            'forgot_password' => $this->forgotPasswordAvailable(),
            'login_notice_flags' => array_values(array_filter(
                ['abgemeldet', 'inaktiv', 'wiederhergestellt', 'registriert', 'zurueckgesetzt'],
                fn(string $flag): bool => isset($query[$flag]) || ($flag === 'inaktiv' && $this->idleLogout),
            )),
        ]), $status);
        return $response->withCookie(Auth::cookieHeader(Auth::LOGIN_CSRF_COOKIE, $token, $this->cookiePath(), Auth::LOGIN_FORM_LIFETIME));
    }

    private function loginSubmit(array $post, array $cookies): Response
    {
        $auth = $this->auth;
        $username = mb_substr(trim((string) ($post['username'] ?? '')), 0, 64);
        $password = (string) ($post['password'] ?? '');
        // A Wavelog token typed into the name field must not end up in the log, the throttle table or the page.
        $logName = $username;
        if (stripos($username, 'wl2_') !== false) {
            $username = '';
            $logName = '(Token im Namensfeld)';
        }
        $remember = ($post['remember'] ?? '') === '1';
        $query = ['weiter' => (string) ($post['weiter'] ?? ''), 'remember' => $remember ? '1' : ''];
        $cookieToken = $cookies[Auth::LOGIN_CSRF_COOKIE] ?? '';
        if (!is_string($cookieToken) || $cookieToken === '' || !hash_equals($cookieToken, (string) ($post['csrf_token'] ?? ''))) {
            return $this->loginPage($query, I18n::t('msg.login_form'), 403, $username);
        }
        $directory = $auth?->directory();
        if ($auth === null || $directory === null) {
            return $this->loginPage($query, I18n::t('msg.login_unavailable'), 503);
        }
        $throttleKey = $logName;
        if ($auth->isThrottled($throttleKey)) {
            $auth->log('login_throttled', $logName);
            return $this->loginPage($query, I18n::t('msg.throttled'), 429, $username);
        }
        $user = $username === '' ? null : $auth->authenticate($username, $password);
        if ($user === null) {
            $auth->recordFailure($throttleKey);
            $auth->log('login_failed', $logName, $username === '' ? '' : $auth->lastFailure());
            return $this->loginPage($query, $this->loginFailureMessage($auth, $username), 200, $username);
        }
        $auth->clearFailures($throttleKey);
        $this->accountIdFor($user);
        if ($this->session !== null) {
            $auth->endSession($this->session);
        }
        [$cookieValue, $this->session] = $auth->startSession($user, $remember);
        $auth->log('login', $user->username);
        $target = $user->mustChangePassword ? '/konto' : self::safeReturnPath((string) ($post['weiter'] ?? ''));
        return Response::redirect($this->basePath . $target)
            ->withCookie(Auth::cookieHeader(Auth::SESSION_COOKIE, $cookieValue, $this->cookiePath(), $remember ? Auth::REMEMBER_LIFETIME : Auth::SESSION_LIFETIME))
            ->withCookie(Auth::cookieHeader(Auth::LOGIN_CSRF_COOKIE, '', $this->cookiePath(), 0));
    }

    private function logout(): Response
    {
        if ($this->auth !== null && $this->session !== null) {
            $this->auth->endSession($this->session);
            $this->auth->log('logout', $this->session->user->username);
        }
        $this->session = null;
        return Response::redirect($this->basePath . '/anmelden?abgemeldet=1')
            ->withCookie(Auth::cookieHeader(Auth::SESSION_COOKIE, '', $this->cookiePath(), 0));
    }

    private function registrationEnabled(): bool
    {
        return $this->store->getGlobalSetting(self::SETTING_REGISTRATION_ENABLED, '0') === '1';
    }

    /** The button and the page stay closed until an administrator turns registration on. */
    private function registrationOpen(): bool
    {
        $auth = $this->auth;
        if ($auth === null || $auth->directory() === null || !$this->registrationEnabled()) {
            return false;
        }
        if ($auth->mode === Auth::MODE_LOCAL && $this->store->countUsers() === 0) {
            return false;
        }
        return $auth->mode === Auth::MODE_LOCAL || $auth->mode === Auth::MODE_WAVELOG;
    }

    private function loginFailureMessage(Auth $auth, string $username): string
    {
        if ($auth->mode !== Auth::MODE_WAVELOG) {
            return I18n::t('msg.bad_login');
        }
        // The local administrator signs in with the local password, so a Wavelog hint would be wrong.
        if ($username !== '' && $this->store->getUserByUsername($username) !== null) {
            return I18n::t('msg.bad_login');
        }
        if ($auth->lastFailure() === I18n::t('auth.password_wrong')) {
            return I18n::t('msg.bad_wavelog_login');
        }
        return I18n::t('msg.bad_login');
    }

    private function registerPage(?string $error = null, int $status = 200, string $username = ''): Response
    {
        if (!$this->registrationOpen()) {
            return Response::redirect($this->basePath . '/anmelden');
        }
        $token = Auth::randomToken();
        $wavelog = ($this->auth?->mode ?? '') === Auth::MODE_WAVELOG;
        $wavelogUrl = rtrim($this->config->wavelogUrl, '/');
        $response = Response::html($this->render('register', [
            'error' => $error,
            'login_csrf' => $token,
            'username' => $username,
            'min_length' => $this->minPasswordLength(),
            'wavelog_register' => $wavelog,
            'wavelog_url' => $wavelogUrl,
        ]), $status);
        return $response->withCookie(Auth::cookieHeader(Auth::LOGIN_CSRF_COOKIE, $token, $this->cookiePath(), Auth::LOGIN_FORM_LIFETIME));
    }

    private function registerSubmit(array $post, array $cookies): Response
    {
        if (!$this->registrationOpen()) {
            return Response::redirect($this->basePath . '/anmelden');
        }
        if (($this->auth?->mode ?? '') === Auth::MODE_WAVELOG) {
            return $this->registerPage(I18n::t('register.wavelog_only'), 403);
        }
        $username = trim((string) ($post['username'] ?? ''));
        $password = (string) ($post['password'] ?? '');
        $cookieToken = $cookies[Auth::LOGIN_CSRF_COOKIE] ?? '';
        if (!is_string($cookieToken) || $cookieToken === '' || !hash_equals($cookieToken, (string) ($post['csrf_token'] ?? ''))) {
            return $this->registerPage(I18n::t('msg.login_form'), 403, $username);
        }
        $auth = $this->auth;
        if ($auth === null || $auth->mode !== Auth::MODE_LOCAL || $auth->localDirectory() === null) {
            return Response::redirect($this->basePath . '/anmelden');
        }
        if ($auth->isThrottled($username !== '' ? $username : 'registrierung')) {
            $auth->log('login_throttled', $username !== '' ? $username : 'registrierung');
            return $this->registerPage(I18n::t('msg.throttled'), 429, $username);
        }
        if (LocalUserDirectory::usernameProblem($username) !== null) {
            return $this->registerPage(I18n::t('users.error.benutzername'), 200, $username);
        }
        if ($this->store->getUserByUsername($username) !== null) {
            $auth->recordFailure($username);
            return $this->registerPage(I18n::t('users.error.vergeben'), 200, $username);
        }
        $minLength = $this->minPasswordLength();
        if (LocalUserDirectory::passwordProblem($password, $minLength) !== null) {
            return $this->registerPage(I18n::t('users.error.passwortregel', $minLength), 200, $username);
        }
        if (!hash_equals($password, (string) ($post['password_repeat'] ?? ''))) {
            return $this->registerPage(I18n::t('users.error.wiederholung'), 200, $username);
        }
        $this->store->createUser($username, LocalUserDirectory::hashPassword($password), AuthUser::ROLE_OPERATOR, false);
        $auth->log('user_registered', $username);
        return Response::redirect($this->basePath . '/anmelden?registriert=1')
            ->withCookie(Auth::cookieHeader(Auth::LOGIN_CSRF_COOKIE, '', $this->cookiePath(), 0));
    }

    private function accessDenied(string $message, int $status): Response
    {
        return Response::html($this->render('access_denied', ['message' => $message]), $status);
    }

    private static function isCallsignApi(string $method, string $path): bool
    {
        return ($method === 'GET' && $path === '/qso-info')
            || ($method === 'POST' && in_array($path, ['/qso-info/email', '/qso-info/status', '/qso-info/sperre'], true));
    }

    private function callsignApiDenied(string $message, int $status): Response
    {
        return Response::bytes(
            json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'application/json; charset=UTF-8',
            $status,
        );
    }

    private function accountPage(array $query, ?string $notice = null, ?string $error = null, int $status = 200, ?array $qthDraft = null): Response
    {
        $user = $this->session?->user;
        $wavelogUser = $user?->source === WavelogUserDirectory::SOURCE;
        $managesPassword = $this->auth?->localDirectory() !== null && $user?->source === LocalUserDirectory::SOURCE;
        $account = $this->account;
        $tokenState = match (true) {
            $account === null => 'none',
            $account['has_token'] && $account['token_invalid'] => 'invalid',
            $account['has_token'] && $this->tokenProblem === 'undecryptable' => 'undecryptable',
            $account['has_token'] => 'stored',
            $account['id'] === Store::LEGACY_ACCOUNT_ID && $this->appTokenConfigured => 'config',
            default => 'missing',
        };
        $errorCode = (string) ($query['fehler'] ?? '');
        $noticeCode = (string) ($query['hinweis'] ?? '');
        $notice ??= isset(self::ACCOUNT_NOTICES[$noticeCode]) ? I18n::t('account.notice.' . $noticeCode) : null;
        $withoutScopes = array_values(array_intersect(
            explode(',', (string) ($query['ohne'] ?? '')),
            self::OPTIONAL_TOKEN_SCOPES,
        ));
        if ($notice !== null && ($query['hinweis'] ?? '') === 'token-gespeichert' && $withoutScopes !== []) {
            $notice .= ' ' . self::optionalScopeNote($withoutScopes);
        }
        return Response::html($this->render('account', [
            'station_id' => (int) ($query['station_id'] ?? 0),
            'notice' => $notice,
            'error' => $error ?? (isset(self::ACCOUNT_ERRORS[$errorCode])
                ? ($errorCode === 'passwortregel' ? I18n::t('account.error.passwortregel', $this->minPasswordLength()) : I18n::t('account.error.' . $errorCode))
                : null),
            'must_change' => $user !== null && $user->mustChangePassword,
            'manages_passwords' => $managesPassword,
            'require_current_password' => !($wavelogUser && $user->mustChangePassword),
            'wavelog_user' => $wavelogUser,
            'auth_mode' => $this->auth?->mode ?? Auth::MODE_OFF,
            'min_length' => $this->minPasswordLength(),
            'qth_stations' => $user !== null && !$user->mustChangePassword ? $this->accountQthStations($qthDraft) : null,
            'token_state' => $tokenState,
            'token_hint' => $account['token_hint'] ?? '',
            'token_owner' => $account['token_owner'] ?? '',
            'token_saved_utc' => self::formatUtcTimestamp((string) ($account['token_saved_at'] ?? '')),
            'zip_available' => class_exists(\ZipArchive::class),
            'last_admin' => $this->isLastLocalAdmin($user),
            'sync_toggle' => $this->adminCanToggleSync(),
            'sync_disabled' => $this->adminSyncDisabled(),
            'contact_email' => $user !== null && !$user->mustChangePassword ? $this->store->accountContact()['email'] : '',
            'notify_mode' => $user !== null && !$user->mustChangePassword ? $this->store->accountContact()['notify_mode'] : Store::NOTIFY_NONE,
        ]), $status);
    }

    private function adminCanToggleSync(): bool
    {
        return $this->auth !== null && ($this->session?->user->isAdmin() ?? false);
    }

    private function adminSyncDisabled(): bool
    {
        return $this->adminCanToggleSync() && $this->store->getSetting(self::SETTING_WAVELOG_SYNC, '1') === '0';
    }

    private function saveOwnSync(array $post): Response
    {
        if (!$this->adminCanToggleSync()) {
            return $this->accessDenied(I18n::t('msg.admin_only'), 403);
        }
        $wantOff = (string) ($post['sync'] ?? '') === 'aus';
        $this->store->setSetting(self::SETTING_WAVELOG_SYNC, $wantOff ? '0' : '1');
        $stationId = (int) ($post['station_id'] ?? 0);
        $params = ['hinweis' => $wantOff ? 'sync-aus' : 'sync-an'];
        if ($stationId > 0) {
            $params['station_id'] = (string) $stationId;
        }
        return Response::redirect($this->basePath . '/konto?' . http_build_query($params));
    }

    private function adminStatsOverview(array $query): Response
    {
        $period = (string) ($query['zeitraum'] ?? 'gesamt');
        if (!in_array($period, Store::STATS_PERIODS, true)) {
            $period = 'gesamt';
        }
        $notice = isset($query['notice']) ? (string) $query['notice'] : null;
        $error = $this->shownPageError(isset($query['error']) ? (string) $query['error'] : null);
        return Response::html($this->render('operator', [
            'sync_disabled' => true,
            'stats_period' => $period,
            'stats' => $this->store->adminOverviewStats(),
            'stations' => [],
            'station' => null,
            'rows' => [],
            'error' => $error,
            'notice' => $notice,
            'hide_paper_sent' => false,
            'hidden_paper_sent_count' => 0,
            'hide_electronic' => false,
            'hidden_electronic_count' => 0,
            'callsign_search' => '',
            'page' => 1,
            'per_page' => self::DEFAULT_PAGE_SIZE,
            'total_items' => 0,
            'total_pages' => 1,
            'page_start' => 0,
            'page_end' => 0,
            'allowed_page_sizes' => self::ALLOWED_PAGE_SIZES,
            'pse_template' => null,
            'tnx_template' => null,
            'pending_requests' => $this->store->countPendingQslRequests(),
        ]));
    }

    private function isLastLocalAdmin(?AuthUser $user): bool
    {
        return $user !== null
            && $user->source === LocalUserDirectory::SOURCE
            && $user->isAdmin()
            && $this->store->countActiveAdmins() <= 1;
    }

    private function exportOwnCards(): Response
    {
        if (!class_exists(\ZipArchive::class)) {
            return $this->accountPage([], null, I18n::t('account.export_unavailable'), 503);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'qsl-export-');
        if ($tmp === false) {
            return $this->accountPage([], null, I18n::t('account.export_failed'), 500);
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            return $this->accountPage([], null, I18n::t('account.export_failed'), 500);
        }
        foreach ($this->store->accountExportFiles() as $file) {
            $zip->addFile($file['path'], $file['folder'] . '/' . $file['name']);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        return new Response(200, $bytes, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="qsl-mail-karten.zip"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function deleteOwnAccount(array $post): Response
    {
        $user = $this->session?->user;
        if ($user === null) {
            return $this->accessDenied(I18n::t('msg.login_required'), 403);
        }
        if ((string) ($post['bestaetigt'] ?? '') !== '1') {
            return Response::redirect($this->basePath . '/konto?fehler=loeschen-bestaetigen');
        }
        if ((string) ($post['karten_exportiert'] ?? '') !== '1') {
            return Response::redirect($this->basePath . '/konto?fehler=loeschen-export');
        }
        if ($this->isLastLocalAdmin($user)) {
            return Response::redirect($this->basePath . '/konto?fehler=letzter-admin');
        }
        $accountId = $this->store->accountId();
        $this->store->purgeAccount($accountId);
        $this->auth?->endSessionsOf($user);
        if ($user->source === LocalUserDirectory::SOURCE && ctype_digit($user->ref)) {
            $this->store->deleteUser((int) $user->ref);
        } elseif ($user->source === WavelogUserDirectory::SOURCE && ctype_digit($user->ref)) {
            $this->store->deleteWavelogUser((int) $user->ref);
        }
        $this->auth?->log('account_deleted', $user->username);
        $this->session = null;
        return Response::redirect($this->basePath . '/anmelden?abgemeldet=1')
            ->withCookie(Auth::cookieHeader(Auth::SESSION_COOKIE, '', $this->cookiePath(), 0));
    }

    private function changeOwnPassword(array $post): Response
    {
        $back = fn(string $param, string $code): Response => Response::redirect($this->basePath . '/konto?' . $param . '=' . $code);
        $session = $this->session;
        $auth = $this->auth;
        $user = $session?->user;
        $local = $auth?->localDirectory() !== null && $user?->source === LocalUserDirectory::SOURCE;
        if ($auth === null || $session === null || $user === null || !$local) {
            return $back('fehler', 'nicht-verfuegbar');
        }
        $current = (string) ($post['current_password'] ?? '');
        $new = (string) ($post['new_password'] ?? '');
        $currentHash = $this->store->getUserById((int) $user->ref)['password_hash'] ?? null;
        $valid = is_string($currentHash) && strlen($current) <= LocalUserDirectory::MAX_PASSWORD_LENGTH && password_verify($current, $currentHash);
        if (!$valid) {
            $auth->log('password_change_failed', $user->username);
            return $back('fehler', 'aktuelles-passwort');
        }
        if (LocalUserDirectory::passwordProblem($new, $this->minPasswordLength()) !== null) {
            return $back('fehler', 'passwortregel');
        }
        if (!hash_equals($new, (string) ($post['new_password_repeat'] ?? ''))) {
            return $back('fehler', 'wiederholung');
        }
        if (hash_equals($current, $new)) {
            return $back('fehler', 'gleich');
        }
        $this->store->updateUserPassword((int) $user->ref, LocalUserDirectory::hashPassword($new), false);
        $this->store->clearPasswordResets((int) $user->ref);
        $auth->endSessionsOf($user, $session->remember ? null : $session);
        $auth->log('password_changed', $user->username);
        $response = $back('hinweis', 'passwort-geaendert');
        if ($session->remember) {
            // The long-lived token ends with the old password; this browser continues with an ordinary session.
            [$cookieValue, $this->session] = $auth->startSession($user);
            $response->withCookie(Auth::cookieHeader(Auth::SESSION_COOKIE, $cookieValue, $this->cookiePath(), Auth::SESSION_LIFETIME));
        }
        return $response;
    }

    private function saveOwnEmail(array $post): Response
    {
        $back = fn(string $param, string $code): Response => Response::redirect($this->basePath . '/konto?' . $param . '=' . $code);
        $email = trim((string) ($post['email'] ?? ''));
        $mode = (string) ($post['notify_mode'] ?? '');
        if ($email !== '' && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || EmailResolve::normalizeEmail($email) === null)) {
            return $back('fehler', 'email');
        }
        if (!in_array($mode, Store::NOTIFY_MODES, true)) {
            return $back('fehler', 'hinweiswahl');
        }
        $this->store->saveAccountContact($email, $mode);
        return $back('hinweis', 'email-gespeichert');
    }

    private function forgotPasswordAvailable(): bool
    {
        return $this->auth !== null && $this->auth->localDirectory() !== null
            && ($this->auth->mode === Auth::MODE_LOCAL || $this->auth->mode === Auth::MODE_WAVELOG);
    }

    private function forgotPage(?string $error = null, ?string $notice = null, int $status = 200, string $username = ''): Response
    {
        if (!$this->forgotPasswordAvailable()) {
            return Response::redirect($this->basePath . '/anmelden');
        }
        $token = Auth::randomToken();
        $response = Response::html($this->render('forgot', [
            'error' => $error,
            'notice' => $notice,
            'login_csrf' => $token,
            'username' => $username,
        ]), $status);
        return $response->withCookie(Auth::cookieHeader(Auth::LOGIN_CSRF_COOKIE, $token, $this->cookiePath(), Auth::LOGIN_FORM_LIFETIME));
    }

    private function forgotSubmit(array $post, array $cookies): Response
    {
        if (!$this->forgotPasswordAvailable()) {
            return Response::redirect($this->basePath . '/anmelden');
        }
        $username = mb_substr(trim((string) ($post['username'] ?? '')), 0, 64);
        $cookieToken = $cookies[Auth::LOGIN_CSRF_COOKIE] ?? '';
        if (!is_string($cookieToken) || $cookieToken === '' || !hash_equals($cookieToken, (string) ($post['csrf_token'] ?? ''))) {
            return $this->forgotPage(I18n::t('msg.login_form'), null, 403, $username);
        }
        $auth = $this->auth;
        $notice = I18n::t('forgot.sent');
        if ($auth === null) {
            return $this->forgotPage(null, $notice);
        }
        if ($auth->isThrottled($username !== '' ? $username : 'passwort-vergessen')) {
            $auth->log('login_throttled', $username !== '' ? $username : 'passwort-vergessen');
            return $this->forgotPage(I18n::t('msg.throttled'), null, 429, $username);
        }
        $this->sendPasswordReset($username);
        return $this->forgotPage(null, $notice, 200, '');
    }

    private function sendPasswordReset(string $username): void
    {
        $auth = $this->auth;
        if ($auth === null || $username === '' || LocalUserDirectory::usernameProblem($username) !== null) {
            return;
        }
        $row = $this->store->getUserByUsername($username);
        if ($row === null || !$row['active']) {
            return;
        }
        $accountId = $this->store->accountIdForIdentity(LocalUserDirectory::SOURCE, (string) $row['id']);
        if ($accountId === null) {
            return;
        }
        $email = $this->store->accountContact($accountId)['email'];
        if ($email === '' || !$this->config->smtpConfigured() || $this->mailer === null) {
            return;
        }
        $now = $auth->now();
        $token = Auth::randomToken();
        $this->store->replacePasswordReset((int) $row['id'], Auth::hashToken($token), $now, $now + Store::PASSWORD_RESET_TTL);
        $url = $this->config->resolvedPublicBaseUrl() . '/passwort-neu?token=' . rawurlencode($token);
        $from = $this->config->smtpFrom !== '' ? $this->config->smtpFrom : 'qsl@localhost';
        $text = I18n::t('forgot.mail_text', $row['username'], $url);
        try {
            $this->mailer->send(SmtpMailer::plain($from, $email, I18n::t('forgot.mail_subject'), $text));
            $auth->log('password_reset_sent', $row['username']);
        } catch (\Throwable) {
            $this->store->clearPasswordResets((int) $row['id']);
            $auth->log('password_reset_failed', $row['username']);
        }
    }

    private function resetPage(array $query, ?string $error = null, int $status = 200): Response
    {
        if (!$this->forgotPasswordAvailable()) {
            return Response::redirect($this->basePath . '/anmelden');
        }
        $raw = (string) ($query['token'] ?? '');
        $valid = $this->resetUser($raw) !== null;
        $token = Auth::randomToken();
        $response = Response::html($this->render('reset', [
            'error' => $error ?? ($valid ? null : I18n::t('reset.invalid')),
            'login_csrf' => $token,
            'reset_token' => $valid ? $raw : '',
            'valid' => $valid,
            'min_length' => $this->minPasswordLength(),
        ]), $valid ? $status : 400);
        return $response->withCookie(Auth::cookieHeader(Auth::LOGIN_CSRF_COOKIE, $token, $this->cookiePath(), Auth::LOGIN_FORM_LIFETIME));
    }

    private function resetSubmit(array $post, array $cookies): Response
    {
        if (!$this->forgotPasswordAvailable()) {
            return Response::redirect($this->basePath . '/anmelden');
        }
        $raw = (string) ($post['token'] ?? '');
        $cookieToken = $cookies[Auth::LOGIN_CSRF_COOKIE] ?? '';
        if (!is_string($cookieToken) || $cookieToken === '' || !hash_equals($cookieToken, (string) ($post['csrf_token'] ?? ''))) {
            return $this->resetPage(['token' => $raw], I18n::t('msg.login_form'), 403);
        }
        $user = $this->resetUser($raw);
        if ($user === null) {
            return $this->resetPage(['token' => $raw], I18n::t('reset.invalid'), 400);
        }
        $password = (string) ($post['password'] ?? '');
        $minLength = $this->minPasswordLength();
        if (LocalUserDirectory::passwordProblem($password, $minLength) !== null) {
            return $this->resetPage(['token' => $raw], I18n::t('users.error.passwortregel', $minLength), 200);
        }
        if (!hash_equals($password, (string) ($post['password_repeat'] ?? ''))) {
            return $this->resetPage(['token' => $raw], I18n::t('users.error.wiederholung'), 200);
        }
        $this->store->updateUserPassword($user['id'], LocalUserDirectory::hashPassword($password), false);
        $this->store->consumePasswordReset(Auth::hashToken($raw));
        $this->store->clearPasswordResets($user['id']);
        $authUser = new AuthUser(LocalUserDirectory::SOURCE, (string) $user['id'], $user['username'], $user['role']);
        $this->auth?->endSessionsOf($authUser);
        $this->auth?->log('password_reset', $user['username']);
        return Response::redirect($this->basePath . '/anmelden?zurueckgesetzt=1')
            ->withCookie(Auth::cookieHeader(Auth::LOGIN_CSRF_COOKIE, '', $this->cookiePath(), 0));
    }

    /** @return array{id:int,username:string,password_hash:string,role:string,active:bool,must_change_password:bool,created_at:string,last_login_at:?string}|null */
    private function resetUser(string $raw): ?array
    {
        if ($this->auth === null || preg_match('/^[A-Za-z0-9_-]{43}$/', $raw) !== 1) {
            return null;
        }
        $found = $this->store->passwordReset(Auth::hashToken($raw), $this->auth->now());
        if ($found === null) {
            return null;
        }
        $user = $this->store->getUserById($found['user_id']);
        return $user !== null && $user['active'] ? $user : null;
    }

    public function notifyAccount(int $accountId, string $kind, string $callsign): void
    {
        if ($accountId < 1 || ($kind !== Store::NOTICE_RECEIVED && $kind !== Store::NOTICE_REQUESTED)) {
            return;
        }
        $contact = $this->store->accountContact($accountId);
        if ($contact['email'] === '' || $contact['notify_mode'] === Store::NOTIFY_NONE) {
            return;
        }
        $now = $this->auth?->now() ?? time();
        if ($contact['notify_mode'] === Store::NOTIFY_DAILY) {
            $this->store->queueNotice($accountId, $kind, $callsign, $now);
            return;
        }
        $this->sendNoticeMail($accountId, $contact['email'], [$kind => [$callsign]]);
    }

    /**
     * Sends the daily digest for accounts that chose one mail per day.
     *
     * @return array{sent:int,skipped:int,failed:int}
     */
    public function sendDailyNotices(?string $day = null): array
    {
        $day ??= (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
        $sent = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($this->store->accountsWithPendingNotices() as $accountId) {
            $contact = $this->store->accountContact($accountId);
            $pending = $this->store->pendingNotices($accountId);
            if ($pending === [] || $contact['email'] === '' || $contact['notify_mode'] !== Store::NOTIFY_DAILY) {
                $skipped++;
                continue;
            }
            if ($contact['daily_sent_on'] === $day) {
                $skipped++;
                continue;
            }
            $grouped = [Store::NOTICE_RECEIVED => [], Store::NOTICE_REQUESTED => []];
            foreach ($pending as $item) {
                $grouped[$item['kind']][] = $item['callsign'];
            }
            if ($this->sendNoticeMail($accountId, $contact['email'], $grouped)) {
                $this->store->markNoticesSent(array_column($pending, 'id'), $this->auth?->now() ?? time());
                $this->store->markDailyNoticeSent($accountId, $day);
                $sent++;
            } else {
                $failed++;
            }
        }
        return ['sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];
    }

    /** @param array<string, list<string>> $grouped */
    private function sendNoticeMail(int $accountId, string $email, array $grouped): bool
    {
        if (!$this->config->smtpConfigured() || $this->mailer === null) {
            return false;
        }
        $received = array_values(array_filter($grouped[Store::NOTICE_RECEIVED] ?? [], static fn(string $call): bool => $call !== ''));
        $requested = array_values(array_filter($grouped[Store::NOTICE_REQUESTED] ?? [], static fn(string $call): bool => $call !== ''));
        if ($received === [] && $requested === []) {
            $received = $grouped[Store::NOTICE_RECEIVED] ?? [];
            $requested = $grouped[Store::NOTICE_REQUESTED] ?? [];
        }
        $lines = [];
        if ($received !== []) {
            $lines[] = ['key' => 'mail_received', 'calls' => $received];
        }
        if ($requested !== []) {
            $lines[] = ['key' => 'mail_requested', 'calls' => $requested];
        }
        if ($lines === []) {
            return false;
        }
        $from = $this->config->smtpFrom !== '' ? $this->config->smtpFrom : 'qsl@localhost';
        $url = $this->config->resolvedPublicBaseUrl() . '/erhaltene-karten';
        $allCalls = array_values(array_unique(array_merge($received, $requested)));
        $language = I18n::language();
        $previousId = $this->store->accountId();
        $previousHadAccount = $this->account !== null;
        try {
            $this->activateAccount($accountId, $this->auth === null && $accountId === Store::LEGACY_ACCOUNT_ID);
            $allVariables = $this->noticeVariables($allCalls);
            $subject = MailTemplates::replaceNoticeSubject($this->noticeTextTemplate($language, 'mail_subject'), $allVariables);
            if ($subject === '') {
                $subject = I18n::text($language, 'notice.mail_subject');
            }
            $parts = [];
            foreach ($lines as $line) {
                $variables = count($lines) === 1 ? $allVariables : $this->noticeVariables($line['calls']);
                $parts[] = MailTemplates::renderNotice($this->noticeTextTemplate($language, $line['key']), $variables, implode(', ', $line['calls']));
            }
            $parts[] = MailTemplates::renderNotice($this->noticeTextTemplate($language, 'mail_footer'), $allVariables, $url, true);
            $message = SmtpMailer::plain(
                $from,
                $email,
                $subject,
                implode("\n\n", array_column($parts, 'text')),
                MailTemplates::noticeDocument(implode("\n", array_column($parts, 'html')), $language),
            );
            if (in_array(true, array_column($parts, 'uses_logo'), true)) {
                $message['uses_logo'] = true;
                $message['inline_logo_cid'] = MailTemplates::INLINE_LOGO_CID;
                $message['inline_logo'] = MailTemplates::logoBytes();
            }
            $this->mailer->send($message);
            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            $this->restoreNoticeAccount($previousId, $previousHadAccount);
        }
    }

    /**
     * @param list<string> $callsigns
     * @return array<string, string>
     */
    private function noticeVariables(array $callsigns): array
    {
        $calls = [];
        foreach ($callsigns as $callsign) {
            $clean = strtoupper(trim($callsign));
            if ($clean !== '' && !in_array($clean, $calls, true)) {
                $calls[] = $clean;
            }
        }
        $fields = ['to_radio' => implode(', ', $calls)];
        $station = $this->tryLoadStation(0);
        $qso = count($calls) === 1 ? $this->noticeQso($calls[0]) : null;
        if ($qso !== null) {
            $stationId = (int) ($qso['station_id'] ?? 0);
            if ($stationId > 0) {
                $station = $this->tryLoadStation($stationId) ?? $station;
            }
            $fields = Mapping::cardFields($qso, $station ?? []);
        } elseif ($station !== null) {
            $fields['station_callsign'] = $station['callsign'] ?? '';
            $fields['station_city'] = $station['city'] ?? '';
            $fields['station_gridsquare'] = $station['gridsquare'] ?? '';
            $fields['station_country'] = $station['country'] ?? '';
        }
        if ($calls !== []) {
            $fields['to_radio'] = implode(', ', $calls);
        }
        return MailTemplates::variablesFromFields($fields, '');
    }

    /** @return array<string, mixed>|null */
    private function noticeQso(string $callsign): ?array
    {
        if ($this->wavelog === null || $callsign === '') {
            return null;
        }
        $until = gmdate('Y-m-d');
        $since = '2000-01-01';
        try {
            $stations = $this->wavelog->listStations();
        } catch (\Throwable) {
            return null;
        }
        foreach ($stations as $station) {
            $stationId = (int) ($station['id'] ?? 0);
            if ($stationId < 1) {
                continue;
            }
            try {
                $found = $this->wavelog->findQsos($stationId, $callsign, $since, $until);
            } catch (\Throwable) {
                continue;
            }
            for ($i = count($found) - 1; $i >= 0; $i--) {
                $qso = $found[$i];
                if (strtoupper(trim((string) ($qso['call'] ?? ''))) === $callsign) {
                    if (empty($qso['station_id'])) {
                        $qso['station_id'] = $stationId;
                    }
                    return $qso;
                }
            }
        }
        return null;
    }

    private function restoreNoticeAccount(int $previousId, bool $previousHadAccount): void
    {
        if ($previousHadAccount) {
            $this->activateAccount($previousId, $this->auth === null && $previousId === Store::LEGACY_ACCOUNT_ID);
            return;
        }
        if ($previousId === Store::GLOBAL_ACCOUNT_ID) {
            $this->deactivateAccount();
            return;
        }
        $this->deactivateAccount();
        $this->store->useAccount($previousId);
    }

    /**
     * Stations of the active account with their Wavelog and own QTH; null when Wavelog cannot be asked.
     *
     * @return list<array<string, mixed>>|null
     */
    private function accountQthStations(?array $draft): ?array
    {
        if ($this->wavelog === null) {
            return null;
        }
        try {
            $stations = $this->wavelog->listStations();
        } catch (\Throwable) {
            return null;
        }
        $own = $this->store->stationQths();
        $rows = [];
        foreach ($stations as $station) {
            $id = is_array($station) ? (int) ($station['id'] ?? 0) : 0;
            if ($id <= 0) {
                continue;
            }
            $wavelog = Mapping::text($station['city'] ?? '');
            $entry = $own[$id] ?? null;
            $effective = self::effectiveQth($wavelog, $entry);
            $shown = $draft !== null && $draft['id'] === $id ? $draft : $entry;
            $rows[] = [
                'id' => $id,
                'callsign' => strtoupper(Mapping::text($station['callsign'] ?? '')),
                'name' => Mapping::text($station['name'] ?? ''),
                'wavelog' => $wavelog,
                'own' => $shown['qth'] ?? '',
                'replace' => $shown['replace'] ?? false,
                'effective' => $effective,
                'uses_own' => $entry !== null && ($wavelog === '' || $entry['replace']),
            ];
        }
        return $rows;
    }

    private function saveOwnQth(array $query, array $post): Response
    {
        if ($this->account === null) {
            return $this->accessDenied(I18n::t('msg.login_required'), 403);
        }
        $id = is_string($post['qth_station'] ?? null) && ctype_digit($post['qth_station']) ? (int) $post['qth_station'] : 0;
        $known = array_column($this->accountQthStations(null) ?? [], 'id');
        if (!in_array($id, $known, true)) {
            return $this->accountPage($query, null, I18n::t('account.qth_unknown_station'), 400);
        }
        $qth = Mapping::normalizeQth(is_string($post['qth'] ?? null) ? $post['qth'] : '');
        $replace = ($post['qth_replace'] ?? '') === '1';
        $length = function_exists('mb_strlen') ? mb_strlen($qth, 'UTF-8') : (int) preg_match_all('/./us', $qth);
        if ($length > self::MAX_QTH_LENGTH) {
            return $this->accountPage($query, null, I18n::t('account.qth_too_long', self::MAX_QTH_LENGTH), 400, ['id' => $id, 'qth' => $qth, 'replace' => $replace]);
        }
        $this->store->setStationQth($id, $qth, $replace);
        $stationId = (int) ($query['station_id'] ?? 0);
        return Response::redirect($this->basePath . '/konto?hinweis=' . ($qth !== '' ? 'qth-gespeichert' : 'qth-entfernt')
            . ($stationId > 0 ? '&station_id=' . $stationId : ''));
    }

    private function saveOwnToken(array $post): Response
    {
        $back = fn(string $param, string $code): Response => Response::redirect($this->basePath . '/konto?' . $param . '=' . $code);
        $user = $this->session?->user;
        $account = $this->account;
        if ($user === null || $account === null) {
            return $back('fehler', 'nicht-verfuegbar');
        }
        $token = trim((string) ($post['wavelog_token'] ?? ''));
        if (!WavelogUserDirectory::looksLikeToken($token)) {
            return $back('fehler', 'token-format');
        }
        $reject = function (string $reason) use ($user): Response {
            $this->auth?->log('token_rejected', $user->username, $reason);
            return $this->accountPage([], null, I18n::t('msg.token_rejected', $reason));
        };
        if ($this->appWavelog === null) {
            return $reject(I18n::t('msg.wavelog_not_configured'));
        }
        try {
            $info = $this->appWavelog->tokenInfo($token, WavelogUserDirectory::TIMEOUT_SECONDS);
        } catch (WavelogError $exc) {
            return $reject($exc->reason());
        }
        $owner = strtoupper(trim((string) ($info['owner'] ?? '')));
        $wavelogUserId = (int) $info['user_id'];
        if ($user->source === WavelogUserDirectory::SOURCE && (string) $wavelogUserId !== $user->ref) {
            return $reject(I18n::t('msg.token_other_account'));
        }
        $scopes = $info['scopes'] ?? null;
        $missing = is_array($scopes) ? array_values(array_diff(self::REQUIRED_TOKEN_SCOPES, $scopes)) : [];
        if ($missing !== []) {
            return $reject(I18n::t(
                'msg.token_missing_scopes',
                implode(', ', $missing),
                implode(', ', array_merge(self::REQUIRED_TOKEN_SCOPES, self::OPTIONAL_TOKEN_SCOPES)),
            ));
        }
        $withoutOptional = is_array($scopes) ? array_values(array_diff(self::OPTIONAL_TOKEN_SCOPES, $scopes)) : [];
        $this->storeAccountToken((int) $account['id'], $token, $owner, $wavelogUserId);
        $this->auth?->log('token_saved', $user->username, 'Wavelog-Konto ' . $owner . ($withoutOptional !== [] ? ', ohne ' . implode(', ', $withoutOptional) : ''));
        return Response::redirect($this->basePath . '/konto?hinweis=token-gespeichert'
            . ($withoutOptional !== [] ? '&ohne=' . rawurlencode(implode(',', $withoutOptional)) : ''));
    }

    /** @param list<string> $scopes */
    private static function optionalScopeNote(array $scopes): string
    {
        $effects = [
            'lookup:read' => I18n::t('msg.scope_lookup'),
            'confirmation:read' => I18n::t('msg.scope_confirmation'),
        ];
        return I18n::t('msg.scope_note', implode('; ', array_map(static fn(string $s): string => $effects[$s] ?? $s, $scopes)));
    }

    private function checkOwnToken(array $query): Response
    {
        if ($this->wavelog === null) {
            try {
                $this->requireWavelog();
            } catch (WavelogError $exc) {
                return $this->accountPage($query, null, $this->pageWavelogError($exc));
            }
        }
        try {
            $info = $this->wavelog->tokenInfo(null, WavelogUserDirectory::TIMEOUT_SECONDS);
            $stations = $this->wavelog->listStations();
        } catch (WavelogError $exc) {
            $this->activateAccount($this->store->accountId());
            return $this->accountPage($query, null, I18n::t('msg.connection_failed', $exc->reason())
                . ($exc->tokenRevoked() ? I18n::t('msg.connection_new_token') : ''));
        }
        $owner = strtoupper(trim((string) ($info['owner'] ?? '')));
        $scopes = $info['scopes'] ?? null;
        $missing = is_array($scopes) ? array_values(array_diff(self::REQUIRED_TOKEN_SCOPES, $scopes)) : [];
        $withoutOptional = is_array($scopes) ? array_values(array_diff(self::OPTIONAL_TOKEN_SCOPES, $scopes)) : [];
        if ($missing !== []) {
            return $this->accountPage($query, null, I18n::t(
                'msg.token_valid_missing',
                $owner !== '' ? $owner : I18n::t('msg.no_callsign'),
                implode(', ', $missing),
            ));
        }
        return $this->accountPage(
            $query,
            I18n::t('msg.connection_ok', $owner !== '' ? $owner : I18n::t('msg.no_callsign'), count($stations))
                . ($withoutOptional !== [] ? ' ' . self::optionalScopeNote($withoutOptional) : ''),
        );
    }

    private function storeAccountToken(int $accountId, string $token, string $owner, int $wavelogUserId): void
    {
        $this->store->saveAccountToken($accountId, $this->vault()->encrypt($token), TokenVault::hint($token), $owner, $wavelogUserId);
        if ($this->store->accountId() === $accountId) {
            $this->activateAccount($accountId);
        }
    }

    private function usersPage(array $query): Response
    {
        return Response::html($this->render('users', [
            'station_id' => (int) ($query['station_id'] ?? 0),
            'notice' => isset(self::USERS_NOTICES[(string) ($query['hinweis'] ?? '')])
                ? I18n::t('users.notice.' . (string) $query['hinweis'])
                : null,
            'error' => isset(self::USERS_ERRORS[(string) ($query['fehler'] ?? '')])
                ? (((string) $query['fehler']) === 'passwortregel'
                    ? I18n::t('users.error.passwortregel', $this->minPasswordLength())
                    : I18n::t('users.error.' . (string) $query['fehler']))
                : null,
            'auth_mode' => $this->auth?->mode ?? Auth::MODE_OFF,
            'users' => array_map(
                static fn(array $user): array => $user + ['last_login_utc' => self::formatUtcTimestamp((string) ($user['last_login_at'] ?? ''))],
                $this->store->listUsers(),
            ),
            'wavelog_users' => array_map(
                static fn(array $user): array => $user + [
                    'first_login_utc' => self::formatUtcTimestamp($user['first_login_at']),
                    'last_login_utc' => self::formatUtcTimestamp($user['last_login_at']),
                ],
                $this->store->listWavelogUsers(),
            ),
            'auth_log' => array_map(
                static fn(array $entry): array => $entry + ['created_at_utc' => self::formatUtcTimestamp($entry['created_at'])],
                $this->store->listAuthLog(50),
            ),
            'min_length' => $this->minPasswordLength(),
            'registration_enabled' => $this->registrationEnabled(),
        ]));
    }

    private function usersAction(string $action, array $post): Response
    {
        $back = fn(string $param, string $code): Response => Response::redirect($this->basePath . '/benutzer?' . $param . '=' . $code);
        $auth = $this->auth;
        $me = $this->session?->user;
        if ($action === 'registrierung') {
            if ($auth === null || $me === null || !$me->isAdmin()) {
                return $back('fehler', 'nicht-verfuegbar');
            }
            $enabled = ((string) ($post['erlaubt'] ?? '')) === '1';
            $this->store->setGlobalSetting(self::SETTING_REGISTRATION_ENABLED, $enabled ? '1' : '0');
            $auth->log($enabled ? 'registration_enabled' : 'registration_disabled', $me->username);
            return $back('hinweis', 'registrierung');
        }
        if ($auth === null || $me === null || $auth->mode !== Auth::MODE_LOCAL || $auth->localDirectory() === null) {
            return $back('fehler', 'nicht-verfuegbar');
        }
        $password = (string) ($post['password'] ?? '');
        $minLength = $this->minPasswordLength();
        $passwordError = static function () use ($password, $post, $minLength): ?string {
            if (LocalUserDirectory::passwordProblem($password, $minLength) !== null) {
                return 'passwortregel';
            }
            return hash_equals($password, (string) ($post['password_repeat'] ?? '')) ? null : 'wiederholung';
        };

        if ($action === 'anlegen') {
            $username = trim((string) ($post['username'] ?? ''));
            $role = (string) ($post['role'] ?? '');
            if (LocalUserDirectory::usernameProblem($username) !== null) {
                return $back('fehler', 'benutzername');
            }
            if (!in_array($role, AuthUser::ROLES, true)) {
                return $back('fehler', 'rolle');
            }
            if ($this->store->getUserByUsername($username) !== null) {
                return $back('fehler', 'vergeben');
            }
            if (($problem = $passwordError()) !== null) {
                return $back('fehler', $problem);
            }
            $this->store->createUser($username, LocalUserDirectory::hashPassword($password), $role, true);
            $auth->log('user_created', $me->username, $username . ' (' . AuthUser::roleLabel($role) . ')');
            return $back('hinweis', 'angelegt');
        }

        $target = $this->store->getUserById((int) ($post['user_id'] ?? 0));
        if ($target === null) {
            return $back('fehler', 'unbekannt');
        }
        if ((string) $target['id'] === $me->ref) {
            return $back('fehler', 'selbst');
        }
        $targetUser = new AuthUser(LocalUserDirectory::SOURCE, (string) $target['id'], $target['username'], $target['role']);
        $removesLastAdmin = $target['role'] === AuthUser::ROLE_ADMIN && $target['active'] && $this->store->countActiveAdmins() <= 1;

        switch ($action) {
            case 'rolle':
                $role = (string) ($post['role'] ?? '');
                if (!in_array($role, AuthUser::ROLES, true)) {
                    return $back('fehler', 'rolle');
                }
                if ($role !== AuthUser::ROLE_ADMIN && $removesLastAdmin) {
                    return $back('fehler', 'letzter-admin');
                }
                $this->store->updateUserRole($target['id'], $role);
                $auth->log('user_role_changed', $me->username, $target['username'] . ' → ' . AuthUser::roleLabel($role));
                return $back('hinweis', 'rolle');
            case 'status':
                $active = (string) ($post['active'] ?? '') === '1';
                if (!$active && $removesLastAdmin) {
                    return $back('fehler', 'letzter-admin');
                }
                $this->store->setUserActive($target['id'], $active);
                if (!$active) {
                    $auth->endSessionsOf($targetUser);
                }
                $auth->log($active ? 'user_activated' : 'user_deactivated', $me->username, $target['username']);
                return $back('hinweis', $active ? 'aktiviert' : 'deaktiviert');
            case 'passwort':
                if (($problem = $passwordError()) !== null) {
                    return $back('fehler', $problem);
                }
                $this->store->updateUserPassword($target['id'], LocalUserDirectory::hashPassword($password), true);
                $auth->endSessionsOf($targetUser);
                $auth->log('user_password_reset', $me->username, $target['username']);
                return $back('hinweis', 'passwort');
            case 'loeschen':
                if ($removesLastAdmin) {
                    return $back('fehler', 'letzter-admin');
                }
                $targetAccount = $this->store->accountIdForIdentity(LocalUserDirectory::SOURCE, (string) $target['id']);
                if ($targetAccount !== null) {
                    $this->store->purgeAccount($targetAccount);
                }
                $this->store->deleteUser($target['id']);
                $auth->endSessionsOf($targetUser);
                $auth->log('user_deleted', $me->username, $target['username']);
                return $back('hinweis', 'geloescht');
        }
        return $back('fehler', 'unbekannt');
    }

    private function render(string $name, array $context): string
    {
        $context['basePath'] = $this->basePath;
        $context['assetBase'] = $this->assetBase;
        $context['assetVersion'] = self::assetVersion();
        $context['faviconVersion'] = self::faviconVersion();
        $context['authUser'] = $this->session?->user;
        $context['backupNav'] = $this->isAdmin();
        $context['noticeNav'] = $this->isAdmin();
        $context['inboxNav'] = $this->isAdmin() && ($name === 'inbox_admin' || $this->auth !== null || $this->config->inboxHost !== '');
        $context['csrfField'] = $this->session !== null
            ? '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($this->session->csrfToken, ENT_QUOTES, 'UTF-8') . '">'
            : '';
        $context['wavelogTheme'] = $this->themeResolver->resolve();
        $context['htmlLang'] = I18n::htmlLang();
        $context['uiLanguages'] = I18n::languages();
        $context['uiLanguage'] = I18n::language();
        $context['tr'] = static fn(string $key, mixed ...$args): string => I18n::t($key, ...$args);
        $context['cookieAsk'] = $this->cookieConsent === null;
        $context['cookieReturn'] = self::safeReturnPath($this->consentReturn);
        if (in_array($name, ['login', 'confirm', 'request'], true)) {
            $context['landingTeaser'] = LandingTeaser::context($this->store, (string) ($context['lang'] ?? I18n::language()));
        }
        extract($context, EXTR_SKIP);
        ob_start();
        require QSLMAIL_ROOT . '/templates/' . $name . '.php';
        return (string) ob_get_clean();
    }

    /** @param array<string, string>|null $messages */
    private function validateUpload(?string $contentType, string $content, ?array $messages = null): void
    {
        $t = $messages ?? ConfirmI18n::messages(ConfirmI18n::DEFAULT_LANG);
        if (strlen($content) > 8 * 1024 * 1024) {
            throw new \RuntimeException($t['err_upload_too_large']);
        }
        $allowed = ['image/png', 'image/jpeg', 'image/webp'];
        $detected = $contentType;
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = $finfo->buffer($content) ?: $contentType;
        }
        if (!in_array($detected, $allowed, true) && !in_array((string) $contentType, $allowed, true)) {
            throw new \RuntimeException($t['err_upload_format']);
        }
        if (@imagecreatefromstring(Cards::withoutColorProfile($content)) === false) {
            throw new \RuntimeException($t['err_upload_invalid_image']);
        }
    }

    /** @return array{0:?string,1:?string,2:bool} */
    private function emailForStartPage(array $qso): array
    {
        $fromQso = EmailResolve::normalizeEmail($qso['email'] ?? null);
        if ($fromQso !== null) {
            return [$fromQso, 'qso', false];
        }
        $cached = $this->cachedCallbook($qso);
        if ($cached !== null) {
            return [$cached[0], $cached[1], false];
        }
        if ($this->qrzLookup === null && $this->hamqthLookup === null) {
            return [null, null, false];
        }
        return [null, null, true];
    }

    /**
     * Looks up missing partner addresses for every account and stores them in that account's cache.
     * The overview reads only the QSO field and this cache.
     *
     * @return array{accounts:int,checked:int,found:int,missing:int,failed:int,skipped:int,incomplete:bool}
     */
    public function lookupMissingAddresses(float $budgetSeconds = 60.0): array
    {
        $deadline = microtime(true) + max(1.0, $budgetSeconds);
        $stats = [
            'accounts' => 0,
            'checked' => 0,
            'found' => 0,
            'missing' => 0,
            'failed' => 0,
            'skipped' => 0,
            'incomplete' => false,
        ];
        $accountIds = $this->config->authMode === Auth::MODE_OFF
            ? [Store::LEGACY_ACCOUNT_ID]
            : $this->store->listAccountIds();
        foreach ($accountIds as $accountId) {
            if (microtime(true) >= $deadline) {
                $stats['incomplete'] = true;
                break;
            }
            $this->activateAccount($accountId, $this->config->authMode === Auth::MODE_OFF);
            if ($this->wavelog === null) {
                $stats['skipped']++;
                continue;
            }
            $stats['accounts']++;
            try {
                $stations = $this->wavelog->listStations();
            } catch (WavelogError) {
                $stats['failed']++;
                continue;
            }
            foreach ($stations as $station) {
                if (microtime(true) >= $deadline) {
                    $stats['incomplete'] = true;
                    break 2;
                }
                try {
                    $qsos = $this->wavelog->listQsos((int) ($station['id'] ?? 0));
                } catch (WavelogError) {
                    $stats['failed']++;
                    continue;
                }
                foreach ($qsos as $qso) {
                    if (microtime(true) >= $deadline) {
                        $stats['incomplete'] = true;
                        break 3;
                    }
                    if ($this->store->isCallsignLocked((string) ($qso['call'] ?? ''))) {
                        $lock = $this->store->callsignLock((string) ($qso['call'] ?? ''));
                        if ($lock !== null) {
                            $this->store->saveCallbookLookup((int) $qso['id'], (string) ($qso['call'] ?? ''), $lock['email'], 'manual');
                        }
                        $stats['skipped']++;
                        continue;
                    }
                    $cached = $this->cachedCallbook($qso);
                    if ($cached !== null && ($cached[1] ?? '') === 'manual') {
                        continue;
                    }
                    if (EmailResolve::normalizeEmail($qso['email'] ?? null) !== null) {
                        continue;
                    }
                    if ($cached !== null) {
                        continue;
                    }
                    $remaining = $deadline - microtime(true);
                    if ($remaining < 0.2) {
                        $stats['incomplete'] = true;
                        break 3;
                    }
                    $this->qrzClient?->setTimeout($remaining);
                    $this->hamqthClient?->setTimeout($remaining);
                    $stats['checked']++;
                    [$email] = $this->lookupAndRemember($qso);
                    if ($this->lookupFailed) {
                        $stats['failed']++;
                    } elseif ($email !== null) {
                        $stats['found']++;
                    } else {
                        $stats['missing']++;
                    }
                    $this->resolveContactNames($qso, true, $deadline, true);
                }
            }
        }
        return $stats;
    }

    /** @return array{0:?string,1:?string} */
    private function resolveStoredOrLookup(array $qso): array
    {
        $fromQso = EmailResolve::normalizeEmail($qso['email'] ?? null);
        if ($fromQso !== null) {
            return [$fromQso, 'qso'];
        }
        $cached = $this->cachedCallbook($qso);
        if ($cached !== null) {
            return $cached;
        }
        return $this->lookupAndRemember($qso);
    }

    /** @return array{0:?string,1:?string} */
    private function resolvePartnerOrLookup(array $qso): array
    {
        [$email, $source, , $locked] = $this->partnerEmail($qso);
        if ($locked || $source === 'manual') {
            return [$email, $source];
        }
        return $this->resolveStoredOrLookup($qso);
    }

    /** @return array{0:?string,1:?string}|null */
    private function cachedCallbook(array $qso): ?array
    {
        $row = $this->store->callbookLookup((int) $qso['id']);
        if ($row === null) {
            return null;
        }
        $email = EmailResolve::normalizeEmail($row['email'] ?? null);
        $source = $email !== null ? (string) ($row['email_source'] ?? '') : null;
        return [$email, $source !== '' ? $source : null];
    }

    /** @return array{0:?string,1:?string} */
    private function lookupAndRemember(array $qso): array
    {
        $this->lookupFailed = false;
        if ($this->store->isCallsignLocked((string) ($qso['call'] ?? ''))) {
            $lock = $this->store->callsignLock((string) ($qso['call'] ?? ''));
            $email = $lock !== null ? EmailResolve::normalizeEmail($lock['email']) : null;
            if ($email !== null) {
                $this->store->saveCallbookLookup((int) $qso['id'], (string) ($qso['call'] ?? ''), $email, 'manual');
            }
            return [$email, $email !== null ? 'lock' : null];
        }
        [$email, $source] = EmailResolve::resolve($qso, $this->qrzLookup, $this->hamqthLookup);
        if ($email !== null || !$this->lookupFailed) {
            $this->store->saveCallbookLookup(
                (int) $qso['id'],
                (string) ($qso['call'] ?? ''),
                $email,
                $source,
            );
        }
        return [$email, $source];
    }

    private function cardFieldsFor(array $qso, array $station, ?array $contact = null): array
    {
        $qsoId = (int) ($qso['id'] ?? 0);
        $options = $qsoId > 0 ? $this->store->cardOptions($qsoId) : null;
        if ($contact === null && $qsoId > 0) {
            $contact = $this->store->contactNames($qsoId);
        }
        return Mapping::cardFields($qso, $station, $options, $contact);
    }

    /** @return array{first_name:string,last_name:string} */
    private function resolveContactNames(array $qso, bool $allowLookup = true, ?float $deadline = null, bool $allowCallbook = true): array
    {
        $direct = Mapping::extractSeparateNames($qso);
        if ($direct['first_name'] !== '' || $direct['last_name'] !== '') {
            return $direct;
        }
        $qsoId = (int) ($qso['id'] ?? 0);
        if ($qsoId > 0) {
            $cached = $this->store->contactNames($qsoId);
            if ($cached !== null) {
                return [
                    'first_name' => $cached['first_name'],
                    'last_name' => $cached['last_name'],
                ];
            }
        }
        $callsign = strtoupper(Mapping::text($qso['call'] ?? ''));
        if (!$allowLookup || $callsign === '') {
            return ['first_name' => '', 'last_name' => ''];
        }
        if ($deadline !== null && ($deadline - microtime(true)) < 0.2) {
            return ['first_name' => '', 'last_name' => ''];
        }
        $timeout = $deadline !== null ? min(20.0, max(0.5, $deadline - microtime(true))) : null;
        if (array_key_exists($callsign, $this->wavelogNameLookups)) {
            $wavelogResult = $this->wavelogNameLookups[$callsign];
        } else {
            $wavelogResult = $this->wavelog?->lookupCallsignNames($callsign, $timeout);
            if ($wavelogResult === null || empty($wavelogResult['transient_error'])) {
                $this->wavelogNameLookups[$callsign] = $wavelogResult;
            }
        }
        if ($wavelogResult !== null && empty($wavelogResult['transient_error'])) {
            $firstName = $wavelogResult['first_name'];
            $lastName = $wavelogResult['last_name'];
            if ($firstName !== '' || $lastName !== '') {
                if ($qsoId > 0) {
                    $this->store->saveContactNames($qsoId, $callsign, $firstName, $lastName, 'wavelog');
                }
                return ['first_name' => $firstName, 'last_name' => $lastName];
            }
            if ($this->qrzClient === null) {
                if ($qsoId > 0) {
                    $this->store->saveContactNames($qsoId, $callsign, '', '', 'wavelog');
                }
                return ['first_name' => '', 'last_name' => ''];
            }
        }
        if ($allowCallbook && $this->qrzClient !== null) {
            $contact = $this->qrzContacts[$callsign] ?? null;
            if ($contact === null) {
                if ($deadline !== null && ($deadline - microtime(true)) < 0.2) {
                    return ['first_name' => '', 'last_name' => ''];
                }
                try {
                    $this->qrzClient->setTimeout($timeout);
                    $contact = $this->qrzClient->lookupContact($callsign);
                    if ($contact !== null) {
                        $this->qrzContacts[$callsign] = $contact;
                    }
                } catch (\Throwable) {
                    return ['first_name' => '', 'last_name' => ''];
                }
            }
            $firstName = Mapping::text($contact['first_name'] ?? '');
            $lastName = Mapping::text($contact['last_name'] ?? '');
            if ($qsoId > 0) {
                $this->store->saveContactNames($qsoId, $callsign, $firstName, $lastName, 'qrz');
            }
            return ['first_name' => $firstName, 'last_name' => $lastName];
        }
        return ['first_name' => '', 'last_name' => ''];
    }

    private function persistPostedCardOptions(array $post): int
    {
        $present = is_array($post['card_present'] ?? null) ? $post['card_present'] : [];
        $pseMap = is_array($post['pse_qsl'] ?? null) ? $post['pse_qsl'] : [];
        $tnxMap = is_array($post['tnx_qsl'] ?? null) ? $post['tnx_qsl'] : [];
        $commentMap = is_array($post['comment'] ?? null) ? $post['comment'] : [];

        $ids = [];
        foreach ([$present, $pseMap, $tnxMap, $commentMap] as $map) {
            foreach (array_keys($map) as $rawId) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $ids[$id] = true;
                }
            }
        }
        $saved = 0;
        foreach (array_keys($ids) as $qsoId) {
            $key = (string) $qsoId;
            $hasPresent = array_key_exists($qsoId, $present) || array_key_exists($key, $present);
            $existing = $this->store->cardOptions($qsoId);

            $pseRaw = $pseMap[$qsoId] ?? ($pseMap[$key] ?? null);
            $tnxRaw = $tnxMap[$qsoId] ?? ($tnxMap[$key] ?? null);
            $commentRaw = $commentMap[$qsoId] ?? ($commentMap[$key] ?? null);

            $pse = $pseRaw !== null
                ? self::toBool($pseRaw)
                : ($hasPresent ? false : ($existing['pse_qsl'] ?? null));
            $tnx = $tnxRaw !== null
                ? self::toBool($tnxRaw)
                : ($hasPresent ? false : ($existing['tnx_qsl'] ?? null));
            $comment = $commentRaw !== null
                ? Mapping::normalizeComment($commentRaw)
                : ($hasPresent ? '' : ($existing['comment'] ?? ''));

            if ($pse === true && $tnx === true) {
                // A single newly posted tick replaces the stored one; both at once resolve to TNX QSL.
                if ($tnxRaw === null) {
                    $tnx = false;
                } else {
                    $pse = false;
                }
            }
            $this->store->saveCardOptions($qsoId, $pse, $tnx, $comment);
            $saved++;
        }
        return $saved;
    }

    private function resolveHidePaperSentFilter(array $query): bool
    {
        if (array_key_exists('hide_paper_sent', $query) || self::toBool($query['filter_submitted'] ?? false)) {
            $enabled = self::toBool($query['hide_paper_sent'] ?? false);
            $this->store->setSetting(self::SETTING_HIDE_PAPER_SENT, $enabled ? '1' : '0');
            return $enabled;
        }
        return self::toBool($this->store->getSetting(self::SETTING_HIDE_PAPER_SENT, '0'));
    }

    private function resolveHideElectronicFilter(array $query): bool
    {
        if (array_key_exists('hide_electronic', $query) || self::toBool($query['filter_submitted'] ?? false)) {
            $enabled = self::toBool($query['hide_electronic'] ?? false);
            $this->store->setSetting(self::SETTING_HIDE_ELECTRONIC, $enabled ? '1' : '0');
            return $enabled;
        }
        return self::toBool($this->store->getSetting(self::SETTING_HIDE_ELECTRONIC, '1'));
    }

    private function resolveHideWavelogUploadedFilter(array $query): bool
    {
        if (array_key_exists('hide_wavelog_uploaded', $query) || self::toBool($query['filter_submitted'] ?? false)) {
            $enabled = self::toBool($query['hide_wavelog_uploaded'] ?? false);
            $this->store->setSetting(self::SETTING_HIDE_WAVELOG_UPLOADED, $enabled ? '1' : '0');
            return $enabled;
        }
        return self::toBool($this->store->getSetting(self::SETTING_HIDE_WAVELOG_UPLOADED, '1'));
    }

    private function resolveCallsignSearch(array $query): string
    {
        if (array_key_exists('callsign', $query)) {
            $value = self::normalizeCallsignSearch((string) $query['callsign']);
            $this->store->setSetting(self::SETTING_OPERATOR_CALLSIGN, $value);
            return $value;
        }
        return self::normalizeCallsignSearch((string) ($this->store->getSetting(self::SETTING_OPERATOR_CALLSIGN, '') ?? ''));
    }

    private static function normalizeCallsignSearch(string $raw): string
    {
        $value = trim($raw);
        if ($value === '') {
            return '';
        }
        return mb_substr($value, 0, self::CALLSIGN_SEARCH_MAX);
    }

    /**
     * @param list<array<string, mixed>> $qsos
     * @return list<array<string, mixed>>
     */
    private static function filterQsosByCallsign(array $qsos, string $needle): array
    {
        $needle = mb_strtolower(trim($needle));
        if ($needle === '') {
            return $qsos;
        }
        return array_values(array_filter(
            $qsos,
            static function (array $qso) use ($needle): bool {
                $call = mb_strtolower((string) ($qso['call'] ?? ''));
                return $call !== '' && str_contains($call, $needle);
            },
        ));
    }

    private function resolvePerPage(array $query, string $settingKey): int
    {
        if (array_key_exists('per_page', $query)) {
            $requested = (int) $query['per_page'];
            if (in_array($requested, self::ALLOWED_PAGE_SIZES, true)) {
                $this->store->setSetting($settingKey, (string) $requested);
                return $requested;
            }
        }
        $stored = (int) ($this->store->getSetting($settingKey, (string) self::DEFAULT_PAGE_SIZE) ?? self::DEFAULT_PAGE_SIZE);
        return in_array($stored, self::ALLOWED_PAGE_SIZES, true) ? $stored : self::DEFAULT_PAGE_SIZE;
    }

    /**
     * @template T
     * @param list<T> $items
     * @return array{items:list<T>,page:int,per_page:int,total_items:int,total_pages:int,start_item:int,end_item:int}
     */
    private static function paginateItems(array $items, int $requestedPage, int $perPage): array
    {
        $totalItems = count($items);
        $totalPages = max(1, (int) ceil($totalItems / $perPage));
        $page = min(max(1, $requestedPage), $totalPages);
        $offset = ($page - 1) * $perPage;
        $slice = array_slice($items, $offset, $perPage);
        $count = count($slice);
        return [
            'items' => $slice,
            'page' => $page,
            'per_page' => $perPage,
            'total_items' => $totalItems,
            'total_pages' => $totalPages,
            'start_item' => $count > 0 ? $offset + 1 : 0,
            'end_item' => $count > 0 ? $offset + $count : 0,
        ];
    }

    private function resolveSelectedTemplateId(array $query): int
    {
        $requested = (int) ($query['template_id'] ?? 0);
        if ($requested > 0 && $this->store->getMailTemplate($requested) !== null) {
            return $requested;
        }
        $stored = (int) ($this->store->getSetting(self::SETTING_SELECTED_TEMPLATE, '0') ?? '0');
        if ($stored > 0 && $this->store->getMailTemplate($stored) !== null) {
            return $stored;
        }
        return (int) $this->store->defaultMailTemplate()['id'];
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,updated_at:string} */
    private function resolveSendTemplate(array $post): array
    {
        $requested = (int) ($post['template_id'] ?? 0);
        if ($requested > 0) {
            $found = $this->store->getMailTemplate($requested);
            if ($found !== null) {
                $this->store->setSetting(self::SETTING_SELECTED_TEMPLATE, (string) $found['id']);
                return $found;
            }
        }
        $stored = (int) ($this->store->getSetting(self::SETTING_SELECTED_TEMPLATE, '0') ?? '0');
        if ($stored > 0) {
            $found = $this->store->getMailTemplate($stored);
            if ($found !== null) {
                return $found;
            }
        }
        return $this->store->defaultMailTemplate();
    }

    private function mailTemplatesPage(array $query): Response
    {
        $templates = $this->store->listMailTemplates();
        $adminTemplates = $this->store->listAdminMailTemplates();
        $stationId = (int) ($query['station_id'] ?? 0);
        $station = $this->tryLoadStation($stationId);
        $effectiveStationId = $station !== null ? (int) ($station['id'] ?? $stationId) : $stationId;
        $isNew = self::toBool($query['neu'] ?? false);
        $requestedId = (int) ($query['id'] ?? 0);
        $requestedKind = (string) ($query['vorgabe'] ?? '');
        $adminKind = in_array($requestedKind, [MailTemplates::KIND_PSE, MailTemplates::KIND_TNX], true) ? $requestedKind : '';
        $editingAdmin = false;
        $copyKind = '';

        if ($isNew) {
            $copyKind = in_array((string) ($query['art'] ?? ''), [MailTemplates::KIND_PSE, MailTemplates::KIND_TNX], true)
                ? (string) $query['art']
                : MailTemplates::KIND_PSE;
            $defaults = $this->store->adminMailTemplate($copyKind);
            $editing = [
                'id' => 0,
                'name' => '',
                'subject' => $defaults['subject'],
                'body' => $defaults['body'],
                'is_default' => false,
                'kind' => $copyKind,
                'updated_at' => '',
            ];
        } elseif ($requestedId > 0) {
            $editing = $this->store->getMailTemplate($requestedId);
            $editing ??= $this->store->adminMailTemplate(MailTemplates::KIND_PSE);
            $editingAdmin = $editing !== null && $this->store->getMailTemplate($requestedId) === null;
        } elseif ($adminKind !== '') {
            $editing = $this->store->adminMailTemplate($adminKind);
            $editingAdmin = true;
        } else {
            $editing = $this->store->adminMailTemplate(MailTemplates::KIND_PSE);
            $editingAdmin = true;
        }

        $editKind = (string) ($editing['kind'] ?? MailTemplates::KIND_PSE);
        $sampleFields = MailTemplates::sampleFields($station);
        $sampleFields['pse_qsl'] = $editKind !== MailTemplates::KIND_TNX;
        $sampleFields['tnx_qsl'] = $editKind === MailTemplates::KIND_TNX;
        $sampleConfirmUrl = $editKind === MailTemplates::KIND_TNX ? '' : $this->confirmUrl('vorschau');
        $sampleVariables = MailTemplates::variablesFromFields($sampleFields, $sampleConfirmUrl);
        $stationCall = $sampleVariables['{{station}}'] !== '' ? $sampleVariables['{{station}}'] : 'DO4XY';
        $sampleAttachment = Store::cardFileName($stationCall, (string) $sampleVariables['{{callsign}}'], null, '3f9a1c0b7d2e4a61');
        $previewCardUrl = $this->localUrl('/design/' . max(0, $effectiveStationId));
        $previewLogoUrl = $this->localUrl('/app-logo');
        $editing['subject'] = MailTemplates::canonicalizePlaceholders((string) ($editing['subject'] ?? ''));
        $editing['body'] = MailHtml::toEditorHtml((string) ($editing['body'] ?? ''));
        $thanks = $this->isAdmin() ? $this->store->adminThanksMail() : $this->store->thanksMail();
        $thanks['subject'] = MailTemplates::canonicalizePlaceholders($thanks['subject']);
        $thanksEditor = $thanks;
        $thanksEditor['body'] = MailHtml::toEditorHtml($thanks['body']);
        $renderedPreview = MailTemplates::render($editing, $sampleVariables, $sampleAttachment, $previewCardUrl, '', $previewLogoUrl);
        $thanksPreview = MailTemplates::render(
            MailTemplates::thanksTemplate(['body' => $editing['body']], $thanks),
            $sampleVariables,
            $sampleAttachment,
            $previewCardUrl,
            '',
            $previewLogoUrl,
        );
        $canEdit = !$editingAdmin || $this->isAdmin();

        return Response::html($this->render('mail_templates', [
            'templates' => $templates,
            'admin_templates' => $adminTemplates,
            'editing' => $editing,
            'editing_admin' => $editingAdmin,
            'can_edit' => $canEdit,
            'is_admin' => $this->isAdmin(),
            'is_new' => $isNew,
            'station_id' => $effectiveStationId,
            'station' => $station,
            'variables' => self::translatedVariables(),
            'sample_variables' => $sampleVariables,
            'sample_attachment' => $sampleAttachment,
            'preview_card_url' => $previewCardUrl,
            'preview_logo_url' => $previewLogoUrl,
            'preview' => $renderedPreview,
            'thanks' => $thanksEditor,
            'thanks_preview' => $thanksPreview,
            'thanks_own' => !$this->isAdmin(),
            'notice' => isset($query['notice']) ? (string) $query['notice'] : null,
            'error' => isset($query['error']) ? (string) $query['error'] : null,
        ]));
    }

    private function saveMailTemplate(array $post): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        $saveAsNew = self::toBool($post['save_as_new'] ?? false);
        $adminKind = (string) ($post['vorgabe'] ?? '');
        $saveAdmin = !$saveAsNew && $this->isAdmin() && in_array($adminKind, [MailTemplates::KIND_PSE, MailTemplates::KIND_TNX], true);
        $id = $saveAsNew || $saveAdmin ? null : ((int) ($post['id'] ?? 0) ?: null);
        $name = (string) ($post['name'] ?? '');
        $subject = (string) ($post['subject'] ?? '');
        $body = (string) ($post['body'] ?? '');
        $kind = (string) ($post['kind'] ?? '');
        $makeDefault = self::toBool($post['is_default'] ?? false);

        if (!$saveAdmin && !$saveAsNew && $id === null && in_array($adminKind, [MailTemplates::KIND_PSE, MailTemplates::KIND_TNX], true) && !$this->isAdmin()) {
            return $this->templateRedirect($stationId, ['vorgabe' => $adminKind, 'error' => I18n::t('msg.template_admin_only')]);
        }

        try {
            if ($saveAdmin) {
                $saved = $this->store->saveAdminMailTemplate($adminKind, $name, $subject, $body);
            } else {
                if ($saveAsNew && in_array($adminKind, [MailTemplates::KIND_PSE, MailTemplates::KIND_TNX], true)) {
                    // The default's form has no tick box; a copy of it is meant for sending.
                    $kind = $adminKind;
                    $makeDefault = true;
                }
                $saved = $this->store->saveMailTemplate($id, $name, $subject, $body, $makeDefault, $kind);
            }
        } catch (\InvalidArgumentException $exc) {
            $params = ['error' => $exc->getMessage()];
            if ($saveAdmin) {
                $params['vorgabe'] = $adminKind;
            } elseif ($id !== null) {
                $params['id'] = $id;
            } else {
                $params['neu'] = '1';
            }
            return $this->templateRedirect($stationId, $params);
        }

        $params = [
            'notice' => $id === null && !$saveAdmin ? I18n::t('msg.template_created') : I18n::t('msg.template_saved'),
        ];
        if ($saveAdmin) {
            $params['vorgabe'] = $adminKind;
        } else {
            $params['id'] = $saved['id'];
        }
        return $this->templateRedirect($stationId, $params);
    }

    private function deleteMailTemplate(array $post): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        $id = (int) ($post['id'] ?? 0);
        $deleted = $this->store->deleteMailTemplate($id);
        $params = $deleted
            ? ['notice' => I18n::t('msg.template_deleted')]
            : ['error' => I18n::t('msg.template_missing')];
        return $this->templateRedirect($stationId, $params);
    }

    private function saveThanksMail(array $post): Response
    {
        $stationId = (int) ($post['station_id'] ?? 0);
        try {
            $save = $this->isAdmin()
                ? $this->store->saveAdminThanksMail(...)
                : $this->store->saveThanksMail(...);
            $save(
                (string) ($post['thanks_name'] ?? ''),
                (string) ($post['thanks_subject'] ?? ''),
                (string) ($post['thanks_body'] ?? ''),
            );
        } catch (\InvalidArgumentException $exc) {
            return $this->templateRedirect($stationId, ['error' => $exc->getMessage()]);
        }
        return $this->templateRedirect($stationId, ['notice' => I18n::t('msg.thanks_saved')]);
    }

    /** @param array<string, scalar> $params */
    private function templateRedirect(int $stationId, array $params): Response
    {
        if ($stationId > 0) {
            $params['station_id'] = $stationId;
        }
        return Response::redirect($this->localUrl('/vorlagen?' . http_build_query($params)));
    }

    private function exportMailTexts(): Response
    {
        if (!$this->isAdmin()) {
            return $this->accessDenied(I18n::t('msg.template_admin_only'), 403);
        }
        $payload = $this->store->exportStandardMailTexts();
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        return new Response(200, (string) $json . "\n", [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="mailtexte.json"',
        ]);
    }

    /** @param array<string, mixed> $files */
    private function importMailTexts(array $post, array $files): Response
    {
        if (!$this->isAdmin()) {
            return $this->accessDenied(I18n::t('msg.template_admin_only'), 403);
        }
        $stationId = (int) ($post['station_id'] ?? 0);
        $upload = is_array($files['mailtexte'] ?? null) ? $files['mailtexte'] : [];
        $tmp = (string) ($upload['tmp_name'] ?? '');
        $params = [];
        if ($stationId > 0) {
            $params['station_id'] = $stationId;
        }
        if ($tmp === '' || !is_file($tmp)) {
            $params['error'] = I18n::t('msg.mail_texts_missing');
            return Response::redirect($this->localUrl('/vorlagen?' . http_build_query($params)));
        }
        $raw = json_decode((string) file_get_contents($tmp), true);
        if (!is_array($raw)) {
            $params['error'] = I18n::t('store.mail_texts_invalid');
            return Response::redirect($this->localUrl('/vorlagen?' . http_build_query($params)));
        }
        try {
            $this->store->importStandardMailTexts($raw);
        } catch (\InvalidArgumentException $exc) {
            $params['error'] = $exc->getMessage();
            return Response::redirect($this->localUrl('/vorlagen?' . http_build_query($params)));
        }
        $params['notice'] = I18n::t('msg.mail_texts_imported');
        return Response::redirect($this->localUrl('/vorlagen?' . http_build_query($params)));
    }

    /**
     * Design shown for a station where no run chose one (template previews, /design/<station>): the
     * preselected design, else the standard card built from the account's own Wavelog station profile.
     */
    private function designPathFor(int $stationId, ?array $station = null): string
    {
        $key = $this->preselectedDesignKey($stationId) ?? self::STANDARD_DESIGN_KEY;
        $design = $this->resolveDesign($key, $stationId, $station) ?? $this->resolveDesign(self::STANDARD_DESIGN_KEY, $stationId, $station);
        return (string) $design['path'];
    }

    private function isAdmin(): bool
    {
        return $this->auth === null || ($this->session?->user->isAdmin() ?? false);
    }

    private static function designKey(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /**
     * Designs the active account may choose for a station: its own designs, the administrators'
     * blank cards and, with a known station, the standard card of that station profile.
     *
     * @return list<array{key:string,name:string,kind:string,design_id:?int,station_id:?int,portrait:bool,image_url:string,copy:bool}>
     */
    private function designChoices(int $stationId, ?array $station): array
    {
        $choices = [];
        foreach ($this->store->listDesigns() as $design) {
            $path = $this->store->designFilePath($design);
            if (!is_file($path)) {
                continue;
            }
            $choices[] = $this->designChoice((string) $design['id'], $design['name'], $design['scope'], $design['id'], $design['station_id'], $stationId, Cards::isPortrait($path));
        }
        if ($station !== null) {
            $choices[] = $this->designChoice(self::STANDARD_DESIGN_KEY, self::standardDesignName($station), 'standard', null, $stationId, $stationId, false);
        }
        $own = [];
        $copies = [];
        $rest = [];
        foreach ($choices as $choice) {
            $choice['copy'] = $choice['kind'] !== Store::DESIGN_OWN && $this->hasLayoutCopy($choice, $stationId);
            if ($choice['copy']) {
                $choice['image_url'] .= '&kopie=1';
                $copies[] = $choice;
            } elseif ($choice['kind'] === Store::DESIGN_OWN) {
                $own[] = $choice;
            } else {
                $rest[] = $choice;
            }
        }
        return array_merge($own, $copies, $rest);
    }

    private function designChoice(string $key, string $name, string $kind, ?int $designId, ?int $designStation, int $stationId, bool $portrait): array
    {
        $query = ['design' => $key] + ($stationId > 0 ? ['station_id' => $stationId] : []);
        return [
            'key' => $key,
            'name' => $name,
            'kind' => $kind,
            'design_id' => $designId,
            'station_id' => $designStation,
            'portrait' => $portrait,
            'image_url' => $this->localUrl('/kartendesign/bild?' . http_build_query($query)),
        ];
    }

    /** @return array{key:string,name:string,kind:string,design_id:?int,path:string}|null */
    private function resolveDesign(string $key, int $stationId, ?array $station = null): ?array
    {
        if ($key === self::STANDARD_DESIGN_KEY) {
            if ($station === null && $stationId > 0) {
                $station = $this->tryLoadStation($stationId);
            }
            return [
                'key' => $key,
                'name' => self::standardDesignName($station),
                'kind' => 'standard',
                'design_id' => null,
                'path' => $this->standardDesignPath($stationId, $station),
            ];
        }
        if (!ctype_digit($key)) {
            return null;
        }
        $design = $this->store->visibleDesign((int) $key);
        if ($design === null) {
            return null;
        }
        $path = $this->store->designFilePath($design);
        if (!is_file($path)) {
            return null;
        }
        return [
            'key' => (string) $design['id'],
            'name' => $design['name'],
            'kind' => $design['scope'],
            'design_id' => $design['id'],
            'file_name' => (string) $design['file_name'],
            'path' => $path,
        ];
    }

    /**
     * The default card chosen for the station, else the last choice for the station, else the account
     * default from the migration; never a design the account cannot use.
     */
    private function preselectedDesignKey(int $stationId): ?string
    {
        $default = $this->store->defaultDesign($stationId);
        if ($default !== null && $default['available']) {
            return $default['key'];
        }
        foreach ([Store::designChoiceSetting($stationId), Store::SETTING_DESIGN_DEFAULT] as $setting) {
            $key = (string) $this->store->getSetting($setting, '');
            if ($key === self::STANDARD_DESIGN_KEY || (ctype_digit($key) && $this->store->visibleDesign((int) $key) !== null)) {
                return $key;
            }
        }
        return null;
    }

    private static function standardDesignName(?array $station): string
    {
        $call = strtoupper(trim(Mapping::text($station['callsign'] ?? '')));
        return $call !== '' ? I18n::t('design.standard_named', $call) : I18n::t('design.standard');
    }

    /** Standard card generated from the account's own Wavelog station profile. */
    private function standardDesignPath(int $stationId, ?array $station): string
    {
        if ($station === null && $stationId > 0) {
            $station = $this->tryLoadStation($stationId);
        }
        $profile = [];
        foreach (['callsign', 'name', 'city', 'gridsquare', 'country'] as $key) {
            $profile[$key] = Mapping::text($station[$key] ?? '');
        }
        $fingerprint = substr(hash('sha256', json_encode(['v1', $profile], JSON_THROW_ON_ERROR)), 0, 16);
        return $this->store->standardDesignPath($stationId, $fingerprint, static fn(): string => Cards::stationDefault($profile));
    }

    /**
     * Wavelog's QTH wins unless it is missing or the user chose to replace it for this station.
     *
     * @param array{qth:string,replace:bool}|null $own
     */
    private static function effectiveQth(string $wavelog, ?array $own): string
    {
        return $own !== null && ($wavelog === '' || $own['replace']) ? $own['qth'] : $wavelog;
    }

    private function withStationQth(array $station, int $stationId): array
    {
        $own = $this->store->stationQths()[(int) ($station['id'] ?? $stationId)] ?? null;
        if ($own !== null) {
            $station['city'] = self::effectiveQth(Mapping::text($station['city'] ?? ''), $own);
        }
        return $station;
    }

    private function withStationQthAll(array $stations): array
    {
        $all = $this->store->stationQths();
        foreach ($stations as $i => $station) {
            $own = is_array($station) ? ($all[(int) ($station['id'] ?? 0)] ?? null) : null;
            if ($own !== null) {
                $stations[$i]['city'] = self::effectiveQth(Mapping::text($station['city'] ?? ''), $own);
            }
        }
        return $stations;
    }

    private function tryLoadStation(int $stationId): ?array
    {
        if ($this->wavelog === null) {
            return null;
        }
        try {
            if ($stationId > 0) {
                return $this->withStationQth($this->wavelog->getStation($stationId), $stationId);
            }
            $stations = $this->withStationQthAll($this->wavelog->listStations());
            foreach ($stations as $item) {
                if (!empty($item['active'])) {
                    return $item;
                }
            }
            return $stations[0] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param list<array<string, mixed>> $qsos
     * @return array{0:?string,1:?string}
     */
    private static function qsoDateRange(array $qsos): array
    {
        $min = null;
        $max = null;
        foreach ($qsos as $qso) {
            [$date] = Mapping::parseQsoDatetime($qso['qso_date'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                return [null, null];
            }
            if ($min === null || $date < $min) {
                $min = $date;
            }
            if ($max === null || $date > $max) {
                $max = $date;
            }
        }
        return [$min, $max];
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $normalized = strtolower(trim((string) $value));
        return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
    }

    private function safeLookup(?callable $fn): ?callable
    {
        if ($fn === null) {
            return null;
        }
        return function (string $callsign) use ($fn): ?string {
            try {
                return $fn($callsign);
            } catch (\Throwable) {
                $this->callbookFailed = true;
                $this->lookupFailed = true;
                return null;
            }
        };
    }
}
