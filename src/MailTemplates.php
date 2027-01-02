<?php
declare(strict_types=1);

namespace QslMail;

final class MailTemplates
{
    public const INLINE_CARD_CID = 'qsl-card@qsl-mail';
    public const INLINE_LOGO_CID = 'qsl-logo@qsl-mail';
    public const KIND_PSE = 'pse';
    public const KIND_TNX = 'tnx';
    public const DEFAULT_NAME = 'Standard (DE/EN)';
    public const DEFAULT_SUBJECT = 'QSL {{station}} <> {{callsign}}';
    public const DEFAULT_BODY = '<p>{{logo}}</p>'
        . '<p>Hallo {{callsign}},</p>'
        . '<p>anbei die QSL-Karte von {{station}}.<br>'
        . 'Bitte den Empfang hier bestätigen und optional die eigene Karte hochladen:<br>'
        . '{{confirm_link}}</p>'
        . '<p>Hello {{callsign}},</p>'
        . '<p>please find the QSL card from {{station}} attached.<br>'
        . 'Confirm receipt and optionally upload your card:<br>'
        . '{{confirm_link}}</p>'
        . '<p>73</p>';
    /** Fixed text for a QSL request that came with the requester's card or photo. */
    public const THANKS_NAME = 'Dank für erhaltene Karte (DE/EN)';
    public const THANKS_SUBJECT = 'QSL {{station}} <> {{callsign}}';
    public const THANKS_BODY = '<p>{{logo}}</p>'
        . '<p>Hallo {{callsign}},</p>'
        . '<p>vielen Dank für das QSO und für die Karte bzw. das Foto zu deiner QSL-Anfrage. Alles ist gut angekommen.<br>'
        . 'Anbei die QSL-Karte von {{station}} für unser QSO am {{date}} um {{time}} UTC.<br>'
        . 'Damit ist unser Austausch abgeschlossen, eine weitere Antwort ist nicht nötig.</p>'
        . '<p>Hello {{callsign}},</p>'
        . '<p>thank you for the QSO and for the card or photo you sent with your QSL request. It arrived safely.<br>'
        . 'Please find attached the QSL card from {{station}} for our QSO on {{date}} at {{time}} UTC.<br>'
        . 'This completes our exchange, no further reply is needed.</p>'
        . '<p>73</p>';
    /** TNX QSL: card attached, no confirmation and no upload request. */
    public const TNX_NAME = 'TNX QSL (DE/EN)';
    public const TNX_SUBJECT = 'QSL {{station}} <> {{callsign}}';
    public const TNX_BODY = '<p>{{logo}}</p>'
        . '<p>Hallo {{callsign}},</p>'
        . '<p>anbei die QSL-Karte von {{station}} für unser QSO am {{date}} um {{time}} UTC.<br>'
        . 'Damit ist der Austausch abgeschlossen.</p>'
        . '<p>Hello {{callsign}},</p>'
        . '<p>please find attached the QSL card from {{station}} for our QSO on {{date}} at {{time}} UTC.<br>'
        . 'This completes our QSL exchange.</p>'
        . '<p>73</p>';

    /** Old German tokens mapped to the English names. {{anrede}} stays resolvable and is not offered. */
    public const PLACEHOLDER_ALIASES = [
        '{{rufzeichen}}' => '{{callsign}}',
        '{{vorname}}' => '{{first_name}}',
        '{{nachname}}' => '{{last_name}}',
        '{{datum}}' => '{{date}}',
        '{{zeit}}' => '{{time}}',
        '{{kommentar}}' => '{{comment}}',
        '{{station_ort}}' => '{{station_city}}',
        '{{station_land}}' => '{{station_country}}',
        '{{bestaetigungslink}}' => '{{confirm_link}}',
        '{{qsl_karte}}' => '{{qsl_card}}',
    ];

    /**
     * @return list<array{token:string,label:string,group:string,description:string}>
     */
    public static function variableDefinitions(): array
    {
        return [
            ['token' => '{{callsign}}', 'label' => 'Rufzeichen', 'group' => 'Kontakt', 'description' => 'Rufzeichen der Gegenstation'],
            ['token' => '{{first_name}}', 'label' => 'Vorname', 'group' => 'Kontakt', 'description' => 'Getrennter Vorname aus Wavelog/QRZ'],
            ['token' => '{{last_name}}', 'label' => 'Nachname', 'group' => 'Kontakt', 'description' => 'Getrennter Nachname aus Wavelog/QRZ'],
            ['token' => '{{name}}', 'label' => 'Name', 'group' => 'Kontakt', 'description' => 'Vor- und Nachname oder gemeinsamer Wavelog-Name'],
            ['token' => '{{date}}', 'label' => 'Datum UTC', 'group' => 'QSO', 'description' => 'QSO-Datum in UTC (JJJJ-MM-TT)'],
            ['token' => '{{time}}', 'label' => 'Zeit UTC', 'group' => 'QSO', 'description' => 'QSO-Uhrzeit in UTC (HH:MM)'],
            ['token' => '{{band}}', 'label' => 'Band', 'group' => 'QSO', 'description' => 'Band, etwa 20m'],
            ['token' => '{{freq}}', 'label' => 'Frequenz', 'group' => 'QSO', 'description' => 'Frequenz in MHz, etwa 14.2'],
            ['token' => '{{mode}}', 'label' => 'Mode', 'group' => 'QSO', 'description' => 'Betriebsart (z. B. SSB, FT8, CW)'],
            ['token' => '{{rst}}', 'label' => 'RST', 'group' => 'QSO', 'description' => 'Gesendeter Rapport (RST)'],
            ['token' => '{{via}}', 'label' => 'QSL Via', 'group' => 'QSO', 'description' => 'QSL-Via aus dem QSO'],
            ['token' => '{{pse_tnx}}', 'label' => 'PSE / TNX', 'group' => 'QSL & Station', 'description' => 'Aktives QSL-Häkchen (PSE QSL oder TNX QSL)'],
            ['token' => '{{pse_qsl}}', 'label' => 'PSE QSL', 'group' => 'QSL & Station', 'description' => 'PSE QSL wenn angehakt, sonst leer'],
            ['token' => '{{tnx_qsl}}', 'label' => 'TNX QSL', 'group' => 'QSL & Station', 'description' => 'TNX QSL wenn angehakt, sonst leer'],
            ['token' => '{{comment}}', 'label' => 'Kommentar', 'group' => 'QSL & Station', 'description' => 'Kommentarfeld der QSL-Karte'],
            ['token' => '{{station}}', 'label' => 'Eigene Station', 'group' => 'QSL & Station', 'description' => 'Rufzeichen des eigenen Stationsprofils'],
            ['token' => '{{station_city}}', 'label' => 'Stationsort', 'group' => 'QSL & Station', 'description' => 'Stadt/Ort aus dem Stationsprofil oder eigenes QTH dieser Station'],
            ['token' => '{{station_locator}}', 'label' => 'Locator', 'group' => 'QSL & Station', 'description' => 'Maidenhead-Locator des Stationsprofils'],
            ['token' => '{{station_country}}', 'label' => 'Stationsland', 'group' => 'QSL & Station', 'description' => 'Land aus dem Stationsprofil'],
            ['token' => '{{confirm_link}}', 'label' => 'Bestätigungslink', 'group' => 'Karte & Link', 'description' => 'Link zum Bestätigen und optionalen Karten-Upload'],
            ['token' => '{{qsl_card}}', 'label' => 'QSL-Karte (Bild)', 'group' => 'Karte & Link', 'description' => 'Bettet die QSL-Karte als Bild in die HTML-Mail ein (im Textteil als Anhang-Hinweis)'],
            ['token' => '{{logo}}', 'label' => 'QSL-Mail-Logo', 'group' => 'Karte & Link', 'description' => 'Bettet das QSL-Mail-Logo als Bild in die HTML-Mail ein'],
        ];
    }

    public static function kindForFields(array $fields): string
    {
        $fields = Mapping::exclusiveTicks($fields);
        return !empty($fields['tnx_qsl']) ? self::KIND_TNX : self::KIND_PSE;
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string} */
    public static function defaultTemplate(): array
    {
        return self::shippedTemplate(self::KIND_PSE);
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string} */
    public static function tnxTemplate(): array
    {
        return self::shippedTemplate(self::KIND_TNX);
    }

    /** @return array{id:int,name:string,subject:string,body:string,is_default:bool,kind:string} */
    public static function shippedTemplate(string $kind): array
    {
        $shipped = self::shippedTexts();
        $key = $kind === self::KIND_TNX ? 'tnx' : 'default';
        return [
            'id' => 0,
            'name' => $shipped[$key]['name'],
            'subject' => $shipped[$key]['subject'],
            'body' => $shipped[$key]['body'],
            'is_default' => true,
            'kind' => $kind === self::KIND_TNX ? self::KIND_TNX : self::KIND_PSE,
        ];
    }

    /**
     * Replaces any saved template, which may ask for a reply. Only the embedded card is kept.
     *
     * @param array{body?:string}|null $usual
     * @param array{name?:string,subject?:string,body?:string}|null $stored
     * @return array{id:int,name:string,subject:string,body:string,is_default:bool}
     */
    public static function thanksTemplate(?array $usual = null, ?array $stored = null): array
    {
        $shipped = self::shippedTexts();
        $name = trim((string) ($stored['name'] ?? '')) ?: $shipped['thanks']['name'];
        $subject = trim((string) ($stored['subject'] ?? '')) ?: $shipped['thanks']['subject'];
        $body = (string) ($stored['body'] ?? '');
        if (trim($body) === '') {
            $body = $shipped['thanks']['body'];
        }
        $inline = self::containsCard((string) ($usual['body'] ?? ''));
        if ($inline && !self::containsCard($body)) {
            $body .= MailHtml::looksLikeHtml($body) ? '<p>{{qsl_card}}</p>' : "\n{{qsl_card}}\n";
        }
        return [
            'id' => 0,
            'name' => $name,
            'subject' => $subject,
            'body' => $body,
            'is_default' => false,
        ];
    }

    /**
     * @return array{default:array{name:string,subject:string,body:string},tnx:array{name:string,subject:string,body:string},thanks:array{name:string,subject:string,body:string}}
     */
    public static function shippedTexts(): array
    {
        $fallback = [
            'default' => [
                'name' => self::DEFAULT_NAME,
                'subject' => self::DEFAULT_SUBJECT,
                'body' => self::DEFAULT_BODY,
            ],
            'tnx' => [
                'name' => self::TNX_NAME,
                'subject' => self::TNX_SUBJECT,
                'body' => self::TNX_BODY,
            ],
            'thanks' => [
                'name' => self::THANKS_NAME,
                'subject' => self::THANKS_SUBJECT,
                'body' => self::THANKS_BODY,
            ],
        ];
        $path = QSLMAIL_ROOT . '/assets/mailtexte.json';
        if (!is_file($path)) {
            return $fallback;
        }
        $raw = json_decode((string) file_get_contents($path), true);
        if (!is_array($raw)) {
            return $fallback;
        }
        foreach (['default', 'tnx', 'thanks'] as $key) {
            if (!is_array($raw[$key] ?? null)) {
                continue;
            }
            foreach (['name', 'subject', 'body'] as $field) {
                $value = trim((string) ($raw[$key][$field] ?? ''));
                if ($value !== '') {
                    $fallback[$key][$field] = $field === 'body' ? (string) $raw[$key][$field] : $value;
                }
            }
        }
        return $fallback;
    }

    public static function canonicalizePlaceholders(string $text): string
    {
        $text = str_ireplace(
            ['%7B%7Blogo%7D%7D', '%7B%7Bqsl_card%7D%7D', '%7B%7Bqsl_karte%7D%7D'],
            ['{{logo}}', '{{qsl_card}}', '{{qsl_card}}'],
            $text,
        );
        return strtr($text, self::PLACEHOLDER_ALIASES);
    }

    public static function containsCard(string $body): bool
    {
        return str_contains($body, '{{qsl_card}}') || str_contains($body, '{{qsl_karte}}');
    }

    public static function containsLogo(string $body): bool
    {
        return str_contains($body, '{{logo}}');
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, string>
     */
    public static function variablesFromFields(array $fields, string $confirmUrl): array
    {
        $theirCall = strtoupper(Mapping::text($fields['to_radio'] ?? ''));
        $firstName = Mapping::text($fields['first_name'] ?? '');
        $lastName = Mapping::text($fields['last_name'] ?? '');
        $fullName = Mapping::text($fields['full_name'] ?? '');
        $displayName = trim($firstName . ' ' . $lastName);
        if ($displayName === '') {
            $displayName = $fullName;
        }
        $salutation = $firstName !== '' ? "{$firstName} ({$theirCall})" : $theirCall;
        $fields = Mapping::exclusiveTicks($fields);
        $pse = !empty($fields['pse_qsl']);
        $tnx = !empty($fields['tnx_qsl']);
        $pseText = $pse ? 'PSE QSL' : '';
        $tnxText = $tnx ? 'TNX QSL' : '';
        $pseTnx = match (true) {
            $pse => 'PSE QSL',
            $tnx => 'TNX QSL',
            default => '',
        };
        $band = Mapping::cardBand($fields['band'] ?? '', $fields['band_mhz'] ?? $fields['freq'] ?? '');
        $freq = trim((string) ($fields['band_mhz'] ?? ''));
        if ($freq === '') {
            $freq = Mapping::formatBandMhz($fields['freq'] ?? '', $fields['band'] ?? '');
        }

        return self::withLegacyAliases([
            '{{callsign}}' => $theirCall,
            '{{first_name}}' => $firstName,
            '{{last_name}}' => $lastName,
            '{{name}}' => $displayName,
            '{{date}}' => Mapping::text($fields['date_utc'] ?? ''),
            '{{time}}' => Mapping::text($fields['time_utc'] ?? ''),
            '{{band}}' => $band,
            '{{freq}}' => Mapping::bandOnCard($freq),
            '{{mode}}' => Mapping::text($fields['mode'] ?? ''),
            '{{rst}}' => Mapping::text($fields['rst'] ?? ''),
            '{{via}}' => Mapping::text($fields['via'] ?? ''),
            '{{pse_tnx}}' => $pseTnx,
            '{{pse_qsl}}' => $pseText,
            '{{tnx_qsl}}' => $tnxText,
            '{{comment}}' => Mapping::text($fields['comment'] ?? ''),
            '{{station}}' => strtoupper(Mapping::text($fields['station_callsign'] ?? '')),
            '{{station_city}}' => Mapping::text($fields['station_city'] ?? ''),
            '{{station_locator}}' => strtoupper(Mapping::text($fields['station_gridsquare'] ?? '')),
            '{{station_country}}' => Mapping::text($fields['station_country'] ?? ''),
            '{{confirm_link}}' => Mapping::text($confirmUrl),
            '{{anrede}}' => $salutation,
        ]);
    }

    /**
     * @param array<string, string> $variables
     * @return array<string, string>
     */
    public static function withLegacyAliases(array $variables): array
    {
        foreach (self::PLACEHOLDER_ALIASES as $old => $new) {
            if (!isset($variables[$old]) && isset($variables[$new])) {
                $variables[$old] = $variables[$new];
            }
        }
        return $variables;
    }

    /** @return array<string, mixed> */
    public static function sampleFields(?array $station = null): array
    {
        return [
            'to_radio' => 'DL1SEP',
            'first_name' => 'Thomas',
            'last_name' => 'Sachs',
            'full_name' => 'Thomas Sachs',
            'via' => 'DIRECT',
            'date_utc' => '2026-12-26',
            'time_utc' => '14:15',
            'band' => '40m',
            'band_mhz' => '7.074',
            'mode' => 'SSB',
            'rst' => '59',
            'pse_qsl' => true,
            'tnx_qsl' => false,
            'comment' => 'vy 73, danke für das QSO!',
            'station_callsign' => strtoupper(Mapping::text($station['callsign'] ?? 'DO4XY')),
            'station_city' => Mapping::text($station['city'] ?? 'Kelkheim'),
            'station_gridsquare' => strtoupper(Mapping::text($station['gridsquare'] ?? 'JO40FD')),
            'station_country' => Mapping::text($station['country'] ?? 'Germany'),
        ];
    }

    /**
     * @param array{subject:string,body:string} $template
     * @param array<string, string> $variables
     * @return array{subject:string,text:string,html:?string,html_fragment:?string,inline_card_cid:?string,inline_logo_cid:?string,uses_inline_card:bool,uses_logo:bool}
     */
    public static function render(
        array $template,
        array $variables,
        string $attachmentName,
        ?string $previewCardUrl = null,
        string $footer = '',
        ?string $previewLogoUrl = null,
    ): array {
        $variables = self::withLegacyAliases($variables);
        $subjectRaw = self::normalizeLineEndings((string) ($template['subject'] ?? self::DEFAULT_SUBJECT));
        $bodyRaw = self::normalizeLineEndings((string) ($template['body'] ?? self::DEFAULT_BODY));
        if (Mapping::text($variables['{{confirm_link}}'] ?? ($variables['{{bestaetigungslink}}'] ?? '')) === '') {
            $bodyRaw = str_replace(['{{confirm_link}}', '{{bestaetigungslink}}'], '', $bodyRaw);
            $subjectRaw = str_replace(['{{confirm_link}}', '{{bestaetigungslink}}'], '', $subjectRaw);
        }
        $htmlBody = MailHtml::looksLikeHtml($bodyRaw);
        if ($htmlBody) {
            $bodyRaw = MailHtml::sanitize($bodyRaw);
        }
        if ($footer !== '') {
            if ($htmlBody) {
                $safeFooter = nl2br(htmlspecialchars($footer, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
                $bodyRaw = rtrim($bodyRaw) . '<p>' . $safeFooter . '</p>';
            } else {
                $bodyRaw = rtrim($bodyRaw) . "\n\n" . $footer . "\n";
            }
        }

        $textReplacements = $variables;
        $textReplacements['{{qsl_card}}'] = '[QSL-Karte im Anhang: ' . $attachmentName . ']';
        $textReplacements['{{qsl_karte}}'] = $textReplacements['{{qsl_card}}'];
        $textReplacements['{{logo}}'] = '';

        $subject = strtr($subjectRaw, $textReplacements);
        $subject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
        if ($subject === '') {
            $subject = 'QSL';
        }

        $usesInlineCard = self::containsCard($bodyRaw);
        $usesLogo = self::containsLogo($bodyRaw);
        $needsHtml = $htmlBody || $usesInlineCard || $usesLogo;
        $inlineCid = $usesInlineCard ? self::INLINE_CARD_CID : null;
        $logoCid = $usesLogo ? self::INLINE_LOGO_CID : null;
        $html = null;
        $htmlFragment = null;

        if ($htmlBody) {
            $text = MailHtml::plainText(strtr($bodyRaw, $textReplacements));
        } else {
            $text = strtr($bodyRaw, $textReplacements);
        }

        if ($needsHtml) {
            $cardSrc = $previewCardUrl !== null ? $previewCardUrl : ('cid:' . self::INLINE_CARD_CID);
            $logoSrc = $previewLogoUrl !== null ? $previewLogoUrl : ('cid:' . self::INLINE_LOGO_CID);
            $stationCall = $variables['{{station}}'] ?? '';
            $theirCall = $variables['{{callsign}}'] ?? ($variables['{{rufzeichen}}'] ?? '');
            $alt = trim('QSL-Karte ' . $stationCall . ($theirCall !== '' ? ' <> ' . $theirCall : ''));
            $htmlFragment = $htmlBody
                ? self::renderUserHtml($bodyRaw, $variables, $cardSrc, $alt, $logoSrc)
                : self::renderHtmlFragment($bodyRaw, $variables, $cardSrc, $alt, $logoSrc);
            $html = '<!DOCTYPE html><html lang="de"><body style="font-family:Segoe UI,Arial,sans-serif;font-size:15px;line-height:1.5;color:#1c1a16;">'
                . $htmlFragment
                . '</body></html>';
        }

        return [
            'subject' => $subject,
            'text' => $text,
            'html' => $html,
            'html_fragment' => $htmlFragment,
            'inline_card_cid' => $inlineCid,
            'inline_logo_cid' => $logoCid,
            'uses_inline_card' => $usesInlineCard,
            'uses_logo' => $usesLogo,
        ];
    }

    public static function normalizeLineEndings(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    public static function logoBytes(): string
    {
        $path = QSLMAIL_ROOT . '/assets/QSL-Mail.png';
        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** @param array<string, string> $variables */
    private static function renderHtmlFragment(
        string $bodyRaw,
        array $variables,
        string $imgSrc,
        string $alt,
        string $logoSrc,
    ): string {
        $cardSentinel = "\x1E__QSL_CARD_IMAGE__\x1F";
        $logoSentinel = "\x1E__QSL_LOGO_IMAGE__\x1F";
        $linkSentinel = "\x1E__CONFIRM_URL__\x1F";
        $confirmUrl = $variables['{{confirm_link}}'] ?? ($variables['{{bestaetigungslink}}'] ?? '');

        $stageReplacements = $variables;
        $stageReplacements['{{qsl_card}}'] = $cardSentinel;
        $stageReplacements['{{qsl_karte}}'] = $cardSentinel;
        $stageReplacements['{{logo}}'] = $logoSentinel;
        if ($confirmUrl !== '') {
            $stageReplacements['{{confirm_link}}'] = $linkSentinel;
            $stageReplacements['{{bestaetigungslink}}'] = $linkSentinel;
        }

        $rendered = strtr($bodyRaw, $stageReplacements);
        $escaped = htmlspecialchars($rendered, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $withBreaks = nl2br($escaped, false);
        $withImages = str_replace(
            [$cardSentinel, $logoSentinel],
            [self::cardHtml($imgSrc, $alt), self::logoHtml($logoSrc)],
            $withBreaks,
        );
        return self::restoreConfirmLink($withImages, $confirmUrl, $linkSentinel);
    }

    /** @param array<string, string> $variables */
    private static function renderUserHtml(
        string $bodyRaw,
        array $variables,
        string $cardSrc,
        string $alt,
        string $logoSrc,
    ): string {
        $html = $bodyRaw;
        $safeCard = htmlspecialchars($cardSrc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeLogo = htmlspecialchars($logoSrc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = str_replace(
            ['src="{{qsl_card}}"', "src='{{qsl_card}}'", 'src="{{qsl_karte}}"', "src='{{qsl_karte}}'"],
            'src="' . $safeCard . '"',
            $html,
        );
        $html = str_replace(['src="{{logo}}"', "src='{{logo}}'"], 'src="' . $safeLogo . '"', $html);
        $html = str_replace(['{{qsl_card}}', '{{qsl_karte}}'], self::cardHtml($cardSrc, $alt), $html);
        $html = str_replace('{{logo}}', self::logoHtml($logoSrc), $html);

        $confirmUrl = $variables['{{confirm_link}}'] ?? ($variables['{{bestaetigungslink}}'] ?? '');
        if ($confirmUrl !== '') {
            $safeUrl = htmlspecialchars($confirmUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html = str_replace(
                ['href="{{confirm_link}}"', "href='{{confirm_link}}'", 'href="{{bestaetigungslink}}"', "href='{{bestaetigungslink}}'"],
                'href="' . $safeUrl . '"',
                $html,
            );
            $html = str_replace(['{{confirm_link}}', '{{bestaetigungslink}}'], '<a href="' . $safeUrl . '">' . $safeUrl . '</a>', $html);
        }

        $replacements = [];
        foreach ($variables as $token => $value) {
            if (in_array($token, ['{{qsl_card}}', '{{qsl_karte}}', '{{logo}}', '{{confirm_link}}', '{{bestaetigungslink}}'], true)) {
                continue;
            }
            $replacements[$token] = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        return strtr($html, $replacements);
    }

    private static function cardHtml(string $imgSrc, string $alt): string
    {
        $safeSrc = htmlspecialchars($imgSrc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeAlt = htmlspecialchars($alt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<div style="margin:12px 0;"><img src="' . $safeSrc . '" alt="' . $safeAlt
            . '" style="display:block;max-width:100%;width:520px;height:auto;border:1px solid #d7d1c4;border-radius:6px;"></div>';
    }

    /**
     * Safe HTML of a notice text. Texts stored before the editor existed are plain text,
     * where %% stood for a literal percent sign.
     */
    public static function noticeHtml(string $text): string
    {
        $text = trim(self::normalizeLineEndings($text));
        if ($text === '') {
            return '';
        }
        if (MailHtml::looksLikeHtml($text) || preg_match('/<\/?[a-z!][^>]*>/i', $text) === 1) {
            $html = MailHtml::sanitize($text);
        } else {
            $html = MailHtml::sanitize(MailHtml::toEditorHtml(str_replace('%%', '%', $text)));
        }
        if (MailHtml::plainText($html) === '' && !str_contains($html, '<img')) {
            return '';
        }
        return MailHtml::looksLikeHtml($html) ? $html : '<p>' . $html . '</p>';
    }

    /** Counts %s in the visible text; percent signs inside link addresses stay untouched. */
    public static function noticePlaceholderCount(string $html): int
    {
        return substr_count(strip_tags($html), '%s');
    }

    /**
     * Fills one notice text. $value replaces %s; with $link it becomes a clickable address.
     *
     * @param array<string, string> $variables
     * @return array{text:string,html:string,uses_logo:bool}
     */
    public static function renderNotice(string $html, array $variables, string $value, bool $link = false, ?string $logoSrc = null): array
    {
        $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = self::noticeHtml($html);
        $usesLogo = self::containsLogo($html);
        $logoSrc = $esc($logoSrc ?? 'cid:' . self::INLINE_LOGO_CID);
        $logo = '<img src="' . $logoSrc . '" alt="QSL-Mail" width="90" height="90" style="display:block;width:90px;height:90px;margin:0 0 12px;">';

        $html = (string) preg_replace_callback('/<img\b[^>]*>/i', static fn(array $m): string => self::containsLogo($m[0]) ? '{{logo}}' : '', $html);
        $plainVars = self::withLegacyAliases($variables);
        $plainVars['{{qsl_card}}'] = $plainVars['{{qsl_karte}}'] = $plainVars['{{logo}}'] = '';
        $plainVars['%s'] = $value;
        $htmlVars = array_map($esc, $plainVars);
        $htmlVars['{{logo}}'] = $logo;

        $out = '';
        $plain = '';
        $inLink = false;
        $href = '';
        $label = '';
        foreach (preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
            if (str_starts_with($part, '<')) {
                if (preg_match('/^<a\b[^>]*href="([^"]*)"/i', $part, $m) === 1) {
                    $inLink = true;
                    $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $label = '';
                } elseif ($inLink && stripos($part, '</a') === 0) {
                    $inLink = false;
                    $address = (string) preg_replace('/^mailto:/i', '', $href);
                    if (preg_match('#^(https?:|mailto:)#i', $href) === 1 && trim($label) !== $address) {
                        $plain .= ' (' . $address . ')';
                    }
                }
                $out .= $part;
                $plain .= $part;
                continue;
            }
            $filled = strtr(html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $plainVars);
            $label .= $filled;
            $plain .= $esc($filled);
            $vars = $htmlVars;
            if ($link && !$inLink) {
                $vars['%s'] = '<a href="' . $esc($value) . '">' . $esc($value) . '</a>';
            }
            $out .= strtr($part, $vars);
        }
        return ['text' => MailHtml::plainText((string) preg_replace('/(<br\s*\/?>)\r?\n/i', '$1', $plain)), 'html' => $out, 'uses_logo' => $usesLogo];
    }

    public static function noticeDocument(string $fragment, string $language): string
    {
        return '<!DOCTYPE html><html lang="' . htmlspecialchars($language, ENT_QUOTES, 'UTF-8')
            . '"><body style="font-family:Segoe UI,Arial,sans-serif;font-size:15px;line-height:1.5;color:#1c1a16;">'
            . $fragment . '</body></html>';
    }

    /** @param array<string, string> $variables */
    public static function replaceNoticeSubject(string $subject, array $variables): string
    {
        $variables = self::withLegacyAliases($variables);
        $variables['{{qsl_card}}'] = '';
        $variables['{{qsl_karte}}'] = '';
        $variables['{{logo}}'] = '';
        $subject = strtr($subject, $variables);
        return trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
    }

    private static function logoHtml(string $imgSrc): string
    {
        $safeSrc = htmlspecialchars($imgSrc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<div style="margin:0 0 12px;"><img src="' . $safeSrc
            . '" alt="QSL-Mail" width="90" height="90" style="display:block;width:90px;height:90px;"></div>';
    }

    private static function restoreConfirmLink(string $html, string $confirmUrl, string $linkSentinel): string
    {
        if ($confirmUrl === '') {
            return $html;
        }
        $safeUrl = htmlspecialchars($confirmUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return str_replace($linkSentinel, '<a href="' . $safeUrl . '">' . $safeUrl . '</a>', $html);
    }
}
