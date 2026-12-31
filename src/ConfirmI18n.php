<?php
declare(strict_types=1);

namespace QslMail;

final class ConfirmI18n
{
    public const DEFAULT_LANG = 'de';

    /** @var array<string, array{code:string,html_lang:string,dir:string,label:string}> */
    public const LANGUAGES = [
        'de' => ['code' => 'de', 'html_lang' => 'de', 'dir' => 'ltr', 'label' => 'Deutsch'],
        'en' => ['code' => 'en', 'html_lang' => 'en', 'dir' => 'ltr', 'label' => 'English'],
        'es' => ['code' => 'es', 'html_lang' => 'es', 'dir' => 'ltr', 'label' => 'Español'],
        'fr' => ['code' => 'fr', 'html_lang' => 'fr', 'dir' => 'ltr', 'label' => 'Français'],
        'it' => ['code' => 'it', 'html_lang' => 'it', 'dir' => 'ltr', 'label' => 'Italiano'],
        'pt' => ['code' => 'pt', 'html_lang' => 'pt', 'dir' => 'ltr', 'label' => 'Português'],
        'ru' => ['code' => 'ru', 'html_lang' => 'ru', 'dir' => 'ltr', 'label' => 'Русский'],
        'uk' => ['code' => 'uk', 'html_lang' => 'uk', 'dir' => 'ltr', 'label' => 'Українська'],
        'tr' => ['code' => 'tr', 'html_lang' => 'tr', 'dir' => 'ltr', 'label' => 'Türkçe'],
        'zh' => ['code' => 'zh', 'html_lang' => 'zh-Hans', 'dir' => 'ltr', 'label' => '简体中文'],
        'ja' => ['code' => 'ja', 'html_lang' => 'ja', 'dir' => 'ltr', 'label' => '日本語'],
    ];

    /** @var array<string, string> */
    private const ALIASES = [
        'deu' => 'de',
        'ger' => 'de',
        'eng' => 'en',
        'spa' => 'es',
        'fra' => 'fr',
        'fre' => 'fr',
        'ita' => 'it',
        'por' => 'pt',
        'rus' => 'ru',
        'ukr' => 'uk',
        'tur' => 'tr',
        'zho' => 'zh',
        'chi' => 'zh',
        'cmn' => 'zh',
        'jpn' => 'ja',
    ];

    /** @var array<string, array<string, string>> */
    private const MESSAGES = [
        'de' => [
            'page_title' => 'QSL-Empfang bestätigen',
            'page_title_tnx' => 'QSL-Karte',
            'preview_prefix' => 'Vorschau',
            'subtitle' => 'Bestätigung des QSL-Karten-Empfangs',
            'subtitle_tnx' => 'Der Austausch ist abgeschlossen.',
            'lang_label' => 'Sprache',
            'card_for' => 'Karte für %s.',
            'sample_qso' => 'Beispiel-QSO',
            'card_alt' => 'QSL-Karte',
            'confirmed_text' => 'Der Empfang ist bestätigt.',
            'uploaded_text' => 'Eine Gegenkarte wurde hochgeladen.',
            'uploaded_alt' => 'Hochgeladene QSL-Karte',
            'upload_label' => 'Eigene QSL-Karte (optional)',
            'file_choose' => 'Datei auswählen',
            'file_none' => 'Keine Datei ausgewählt',
            'btn_confirm' => 'Empfang bestätigen',
            'btn_upload' => 'Karte hochladen',
            'btn_back_templates' => 'Zurück zu den E-Mail-Vorlagen',
            'err_invalid_link' => 'Dieser Bestätigungslink ist ungültig.',
            'notice_confirmed' => 'Empfang bestätigt. Vielen Dank.',
            'notice_preview' => 'Vorschau der Bestätigungsseite (nur lesend — kein Versand, kein Upload, keine Änderung in Wavelog).',
            'notice_preview_post' => 'Vorschau-Modus: Es wurden keine Daten gespeichert, keine Datei hochgeladen und nichts an Wavelog gesendet.',
            'err_upload_too_large' => 'Die Datei ist größer als 8 MB.',
            'err_upload_format' => 'Bitte ein Bild im Format PNG, JPEG oder WebP hochladen.',
            'err_upload_invalid_image' => 'Die hochgeladene Datei ist kein gültiges Bild.',
            'drop_hint' => 'oder Bild hier ablegen',
            'nocard_title' => 'Noch keine QSL-Karte ausgewählt',
            'nocard_text' => 'Sie haben keine QSL-Karte hochgeladen. Möchten Sie stattdessen ein schönes Foto aus Ihrer Gegend, von Ihrem Shack oder von sich selbst hochladen?',
            'nocard_upload' => 'Bild auswählen',
            'nocard_confirm' => 'Ohne Karte bestätigen',
        ],
        'en' => [
            'page_title' => 'Confirm QSL receipt',
            'page_title_tnx' => 'QSL card',
            'preview_prefix' => 'Preview',
            'subtitle' => 'Confirm receipt of your QSL card',
            'subtitle_tnx' => 'This exchange is complete.',
            'lang_label' => 'Language',
            'card_for' => 'Card for %s.',
            'sample_qso' => 'Sample QSO',
            'card_alt' => 'QSL card',
            'confirmed_text' => 'Receipt has been confirmed.',
            'uploaded_text' => 'A return QSL card has been uploaded.',
            'uploaded_alt' => 'Uploaded QSL card',
            'upload_label' => 'Your own QSL card (optional)',
            'file_choose' => 'Choose file',
            'file_none' => 'No file selected',
            'btn_confirm' => 'Confirm receipt',
            'btn_upload' => 'Upload card',
            'btn_back_templates' => 'Back to email templates',
            'err_invalid_link' => 'This confirmation link is invalid.',
            'notice_confirmed' => 'Receipt confirmed. Thank you.',
            'notice_preview' => 'Confirmation page preview (read-only — no sending, no upload, no changes in Wavelog).',
            'notice_preview_post' => 'Preview mode: No data was saved, no file was uploaded, and nothing was sent to Wavelog.',
            'err_upload_too_large' => 'The file is larger than 8 MB.',
            'err_upload_format' => 'Please upload a PNG, JPEG, or WebP image.',
            'err_upload_invalid_image' => 'The uploaded file is not a valid image.',
            'drop_hint' => 'or drop an image here',
            'nocard_title' => 'No QSL card selected yet',
            'nocard_text' => 'You have not uploaded a QSL card. Would you like to upload a nice photo from your area, of your shack, or of yourself instead?',
            'nocard_upload' => 'Choose an image',
            'nocard_confirm' => 'Confirm without a card',
        ],
        'es' => [
            'page_title' => 'Confirmar recepción de QSL',
            'page_title_tnx' => 'Tarjeta QSL',
            'preview_prefix' => 'Vista previa',
            'subtitle' => 'Confirmación de recepción de tarjeta QSL',
            'subtitle_tnx' => 'El intercambio está cerrado.',
            'lang_label' => 'Idioma',
            'card_for' => 'Tarjeta para %s.',
            'sample_qso' => 'QSO de ejemplo',
            'card_alt' => 'Tarjeta QSL',
            'confirmed_text' => 'La recepción está confirmada.',
            'uploaded_text' => 'Se ha subido una tarjeta QSL de respuesta.',
            'uploaded_alt' => 'Tarjeta QSL subida',
            'upload_label' => 'Tu propia tarjeta QSL (opcional)',
            'file_choose' => 'Elegir archivo',
            'file_none' => 'Ningún archivo seleccionado',
            'btn_confirm' => 'Confirmar recepción',
            'btn_upload' => 'Subir tarjeta',
            'btn_back_templates' => 'Volver a las plantillas de correo',
            'err_invalid_link' => 'Este enlace de confirmación no es válido.',
            'notice_confirmed' => 'Recepción confirmada. Muchas gracias.',
            'notice_preview' => 'Vista previa de la página de confirmación (solo lectura: sin envío, sin subida y sin cambios en Wavelog).',
            'notice_preview_post' => 'Modo vista previa: no se guardó ningún dato, no se subió ningún archivo y no se envió nada a Wavelog.',
            'err_upload_too_large' => 'El archivo supera los 8 MB.',
            'err_upload_format' => 'Sube una imagen en formato PNG, JPEG o WebP.',
            'err_upload_invalid_image' => 'El archivo subido no es una imagen válida.',
            'drop_hint' => 'o suelta una imagen aquí',
            'nocard_title' => 'Aún no has seleccionado una tarjeta QSL',
            'nocard_text' => 'No has subido ninguna tarjeta QSL. ¿Te gustaría subir en su lugar una bonita foto de tu zona, de tu cuarto de radio o de ti?',
            'nocard_upload' => 'Elegir una imagen',
            'nocard_confirm' => 'Confirmar sin tarjeta',
        ],
        'fr' => [
            'page_title' => 'Confirmer la réception QSL',
            'page_title_tnx' => 'Carte QSL',
            'preview_prefix' => 'Aperçu',
            'subtitle' => 'Confirmation de réception de la carte QSL',
            'subtitle_tnx' => 'L’échange est terminé.',
            'lang_label' => 'Langue',
            'card_for' => 'Carte pour %s.',
            'sample_qso' => 'QSO d’exemple',
            'card_alt' => 'Carte QSL',
            'confirmed_text' => 'La réception est confirmée.',
            'uploaded_text' => 'Une carte QSL en retour a été téléversée.',
            'uploaded_alt' => 'Carte QSL téléversée',
            'upload_label' => 'Votre propre carte QSL (facultatif)',
            'file_choose' => 'Choisir un fichier',
            'file_none' => 'Aucun fichier sélectionné',
            'btn_confirm' => 'Confirmer la réception',
            'btn_upload' => 'Téléverser la carte',
            'btn_back_templates' => 'Retour aux modèles d’e-mail',
            'err_invalid_link' => 'Ce lien de confirmation n’est pas valide.',
            'notice_confirmed' => 'Réception confirmée. Merci beaucoup.',
            'notice_preview' => 'Aperçu de la page de confirmation (lecture seule — aucun envoi, aucun téléversement, aucune modification dans Wavelog).',
            'notice_preview_post' => 'Mode aperçu : aucune donnée n’a été enregistrée, aucun fichier n’a été téléversé et rien n’a été envoyé à Wavelog.',
            'err_upload_too_large' => 'Le fichier dépasse 8 Mo.',
            'err_upload_format' => 'Veuillez téléverser une image au format PNG, JPEG ou WebP.',
            'err_upload_invalid_image' => 'Le fichier téléversé n’est pas une image valide.',
            'drop_hint' => 'ou déposez une image ici',
            'nocard_title' => 'Aucune carte QSL sélectionnée',
            'nocard_text' => 'Vous n’avez pas téléversé de carte QSL. Souhaitez-vous plutôt téléverser une belle photo de votre région, de votre station ou de vous-même ?',
            'nocard_upload' => 'Choisir une image',
            'nocard_confirm' => 'Confirmer sans carte',
        ],
        'it' => [
            'page_title' => 'Conferma ricezione QSL',
            'page_title_tnx' => 'Cartolina QSL',
            'preview_prefix' => 'Anteprima',
            'subtitle' => 'Conferma di ricezione della cartolina QSL',
            'subtitle_tnx' => 'Lo scambio è concluso.',
            'lang_label' => 'Lingua',
            'card_for' => 'Cartolina per %s.',
            'sample_qso' => 'QSO di esempio',
            'card_alt' => 'Cartolina QSL',
            'confirmed_text' => 'La ricezione è stata confermata.',
            'uploaded_text' => 'È stata caricata una cartolina QSL di risposta.',
            'uploaded_alt' => 'Cartolina QSL caricata',
            'upload_label' => 'La tua cartolina QSL (opzionale)',
            'file_choose' => 'Scegli file',
            'file_none' => 'Nessun file selezionato',
            'btn_confirm' => 'Conferma ricezione',
            'btn_upload' => 'Carica cartolina',
            'btn_back_templates' => 'Torna ai modelli e-mail',
            'err_invalid_link' => 'Questo link di conferma non è valido.',
            'notice_confirmed' => 'Ricezione confermata. Grazie mille.',
            'notice_preview' => 'Anteprima della pagina di conferma (sola lettura — nessun invio, nessun caricamento, nessuna modifica in Wavelog).',
            'notice_preview_post' => 'Modalità anteprima: nessun dato è stato salvato, nessun file è stato caricato e nulla è stato inviato a Wavelog.',
            'err_upload_too_large' => 'Il file supera gli 8 MB.',
            'err_upload_format' => 'Carica un’immagine in formato PNG, JPEG o WebP.',
            'err_upload_invalid_image' => 'Il file caricato non è un’immagine valida.',
            'drop_hint' => 'oppure trascina qui un’immagine',
            'nocard_title' => 'Nessuna cartolina QSL selezionata',
            'nocard_text' => 'Non hai caricato nessuna cartolina QSL. Vuoi caricare al suo posto una bella foto della tua zona, della tua stazione radio o di te?',
            'nocard_upload' => 'Scegli un’immagine',
            'nocard_confirm' => 'Conferma senza cartolina',
        ],
        'pt' => [
            'page_title' => 'Confirmar recebimento de QSL',
            'page_title_tnx' => 'Cartão QSL',
            'preview_prefix' => 'Pré-visualização',
            'subtitle' => 'Confirmação de recebimento do cartão QSL',
            'subtitle_tnx' => 'A troca está concluída.',
            'lang_label' => 'Idioma',
            'card_for' => 'Cartão para %s.',
            'sample_qso' => 'QSO de exemplo',
            'card_alt' => 'Cartão QSL',
            'confirmed_text' => 'O recebimento foi confirmado.',
            'uploaded_text' => 'Um cartão QSL de resposta foi enviado.',
            'uploaded_alt' => 'Cartão QSL enviado',
            'upload_label' => 'Seu próprio cartão QSL (opcional)',
            'file_choose' => 'Escolher arquivo',
            'file_none' => 'Nenhum arquivo selecionado',
            'btn_confirm' => 'Confirmar recebimento',
            'btn_upload' => 'Enviar cartão',
            'btn_back_templates' => 'Voltar aos modelos de e-mail',
            'err_invalid_link' => 'Este link de confirmação é inválido.',
            'notice_confirmed' => 'Recebimento confirmado. Muito obrigado.',
            'notice_preview' => 'Pré-visualização da página de confirmação (somente leitura — sem envio, sem upload e sem alterações no Wavelog).',
            'notice_preview_post' => 'Modo pré-visualização: nenhum dado foi salvo, nenhum arquivo foi enviado e nada foi enviado ao Wavelog.',
            'err_upload_too_large' => 'O arquivo é maior que 8 MB.',
            'err_upload_format' => 'Envie uma imagem no formato PNG, JPEG ou WebP.',
            'err_upload_invalid_image' => 'O arquivo enviado não é uma imagem válida.',
            'drop_hint' => 'ou solte uma imagem aqui',
            'nocard_title' => 'Nenhum cartão QSL selecionado',
            'nocard_text' => 'Você não enviou nenhum cartão QSL. Gostaria de enviar, em vez disso, uma bela foto da sua região, do seu shack ou de você?',
            'nocard_upload' => 'Escolher uma imagem',
            'nocard_confirm' => 'Confirmar sem cartão',
        ],
        'ru' => [
            'page_title' => 'Подтвердить получение QSL',
            'page_title_tnx' => 'QSL-карточка',
            'preview_prefix' => 'Предпросмотр',
            'subtitle' => 'Подтверждение получения QSL-карточки',
            'subtitle_tnx' => 'Обмен завершён.',
            'lang_label' => 'Язык',
            'card_for' => 'Карточка для %s.',
            'sample_qso' => 'Пример QSO',
            'card_alt' => 'QSL-карточка',
            'confirmed_text' => 'Получение подтверждено.',
            'uploaded_text' => 'Ответная QSL-карточка загружена.',
            'uploaded_alt' => 'Загруженная QSL-карточка',
            'upload_label' => 'Ваша QSL-карточка (необязательно)',
            'file_choose' => 'Выбрать файл',
            'file_none' => 'Файл не выбран',
            'btn_confirm' => 'Подтвердить получение',
            'btn_upload' => 'Загрузить карточку',
            'btn_back_templates' => 'Назад к шаблонам писем',
            'err_invalid_link' => 'Эта ссылка подтверждения недействительна.',
            'notice_confirmed' => 'Получение подтверждено. Большое спасибо.',
            'notice_preview' => 'Предпросмотр страницы подтверждения (только чтение — без отправки, без загрузки и без изменений в Wavelog).',
            'notice_preview_post' => 'Режим предпросмотра: данные не сохранены, файл не загружен и ничего не отправлено в Wavelog.',
            'err_upload_too_large' => 'Размер файла превышает 8 МБ.',
            'err_upload_format' => 'Загрузите изображение в формате PNG, JPEG или WebP.',
            'err_upload_invalid_image' => 'Загруженный файл не является допустимым изображением.',
            'drop_hint' => 'или перетащите изображение сюда',
            'nocard_title' => 'QSL-карточка не выбрана',
            'nocard_text' => 'Вы не загрузили QSL-карточку. Хотите вместо неё загрузить красивое фото ваших мест, вашей радиорубки или себя?',
            'nocard_upload' => 'Выбрать изображение',
            'nocard_confirm' => 'Подтвердить без карточки',
        ],
        'uk' => [
            'page_title' => 'Підтвердити отримання QSL',
            'page_title_tnx' => 'QSL-картка',
            'preview_prefix' => 'Попередній перегляд',
            'subtitle' => 'Підтвердження отримання QSL-картки',
            'subtitle_tnx' => 'Обмін завершено.',
            'lang_label' => 'Мова',
            'card_for' => 'Картка для %s.',
            'sample_qso' => 'Приклад QSO',
            'card_alt' => 'QSL-картка',
            'confirmed_text' => 'Отримання підтверджено.',
            'uploaded_text' => 'QSL-картку у відповідь завантажено.',
            'uploaded_alt' => 'Завантажена QSL-картка',
            'upload_label' => 'Ваша QSL-картка (необов’язково)',
            'file_choose' => 'Вибрати файл',
            'file_none' => 'Файл не вибрано',
            'btn_confirm' => 'Підтвердити отримання',
            'btn_upload' => 'Завантажити картку',
            'btn_back_templates' => 'Назад до шаблонів листів',
            'err_invalid_link' => 'Це посилання для підтвердження недійсне.',
            'notice_confirmed' => 'Отримання підтверджено. Щиро дякуємо.',
            'notice_preview' => 'Попередній перегляд сторінки підтвердження (лише читання — без надсилання, без завантаження та без змін у Wavelog).',
            'notice_preview_post' => 'Режим попереднього перегляду: дані не збережено, файл не завантажено і нічого не надіслано до Wavelog.',
            'err_upload_too_large' => 'Розмір файлу перевищує 8 МБ.',
            'err_upload_format' => 'Будь ласка, завантажте зображення у форматі PNG, JPEG або WebP.',
            'err_upload_invalid_image' => 'Завантажений файл не є коректним зображенням.',
            'drop_hint' => 'або перетягніть зображення сюди',
            'nocard_title' => 'QSL-картку не вибрано',
            'nocard_text' => 'Ви не завантажили QSL-картку. Бажаєте натомість завантажити гарне фото вашої місцевості, вашої радіорубки або себе?',
            'nocard_upload' => 'Вибрати зображення',
            'nocard_confirm' => 'Підтвердити без картки',
        ],
        'tr' => [
            'page_title' => 'QSL alımını onayla',
            'page_title_tnx' => 'QSL kartı',
            'preview_prefix' => 'Önizleme',
            'subtitle' => 'QSL kartı alım onayı',
            'subtitle_tnx' => 'Bu değişim tamamlandı.',
            'lang_label' => 'Dil',
            'card_for' => '%s için kart.',
            'sample_qso' => 'Örnek QSO',
            'card_alt' => 'QSL kartı',
            'confirmed_text' => 'Alım onaylandı.',
            'uploaded_text' => 'Karşılık QSL kartı yüklendi.',
            'uploaded_alt' => 'Yüklenen QSL kartı',
            'upload_label' => 'Kendi QSL kartınız (isteğe bağlı)',
            'file_choose' => 'Dosya seç',
            'file_none' => 'Dosya seçilmedi',
            'btn_confirm' => 'Alımı onayla',
            'btn_upload' => 'Kartı yükle',
            'btn_back_templates' => 'E-posta şablonlarına dön',
            'err_invalid_link' => 'Bu onay bağlantısı geçersiz.',
            'notice_confirmed' => 'Alım onaylandı. Çok teşekkür ederiz.',
            'notice_preview' => 'Onay sayfası önizlemesi (salt okunur — gönderim yok, yükleme yok, Wavelog’da değişiklik yok).',
            'notice_preview_post' => 'Önizleme modu: Hiçbir veri kaydedilmedi, dosya yüklenmedi ve Wavelog’a hiçbir şey gönderilmedi.',
            'err_upload_too_large' => 'Dosya 8 MB sınırından büyük.',
            'err_upload_format' => 'Lütfen PNG, JPEG veya WebP formatında bir görsel yükleyin.',
            'err_upload_invalid_image' => 'Yüklenen dosya geçerli bir görsel değil.',
            'drop_hint' => 'veya görseli buraya bırakın',
            'nocard_title' => 'Henüz QSL kartı seçilmedi',
            'nocard_text' => 'Bir QSL kartı yüklemediniz. Bunun yerine yaşadığınız bölgeden, telsiz odanızdan veya kendinizden güzel bir fotoğraf yüklemek ister misiniz?',
            'nocard_upload' => 'Görsel seç',
            'nocard_confirm' => 'Kart olmadan onayla',
        ],
        'zh' => [
            'page_title' => '确认收到 QSL 卡片',
            'page_title_tnx' => 'QSL 卡片',
            'preview_prefix' => '预览',
            'subtitle' => 'QSL 卡片收悉确认',
            'subtitle_tnx' => '本次交换已经完成。',
            'lang_label' => '语言',
            'card_for' => '发给 %s 的卡片。',
            'sample_qso' => '示例 QSO',
            'card_alt' => 'QSL 卡片',
            'confirmed_text' => '已确认收到。',
            'uploaded_text' => '已上传回寄的 QSL 卡片。',
            'uploaded_alt' => '已上传的 QSL 卡片',
            'upload_label' => '上传您的 QSL 卡片（可选）',
            'file_choose' => '选择文件',
            'file_none' => '未选择文件',
            'btn_confirm' => '确认收到',
            'btn_upload' => '上传卡片',
            'btn_back_templates' => '返回邮件模板',
            'err_invalid_link' => '此确认链接无效。',
            'notice_confirmed' => '已确认收到，非常感谢。',
            'notice_preview' => '确认页面预览（仅只读——不会发送邮件、不会上传文件，也不会更改 Wavelog）。',
            'notice_preview_post' => '预览模式：未保存任何数据，未上传任何文件，也未向 Wavelog 发送任何更改。',
            'err_upload_too_large' => '文件大小超过 8 MB。',
            'err_upload_format' => '请上传 PNG、JPEG 或 WebP 格式的图片。',
            'err_upload_invalid_image' => '上传的文件不是有效的图片。',
            'drop_hint' => '或将图片拖放到此处',
            'nocard_title' => '尚未选择 QSL 卡片',
            'nocard_text' => '您还没有上传 QSL 卡片。要不要改为上传一张您所在地区、您的电台室或您本人的漂亮照片？',
            'nocard_upload' => '选择图片',
            'nocard_confirm' => '不附卡片直接确认',
        ],
        'ja' => [
            'page_title' => 'QSLカードの受領確認',
            'page_title_tnx' => 'QSLカード',
            'preview_prefix' => 'プレビュー',
            'subtitle' => 'QSLカードの受領を確認してください',
            'subtitle_tnx' => 'この交換は完了しています。',
            'lang_label' => '言語',
            'card_for' => '%s 宛てのカードです。',
            'sample_qso' => 'サンプル QSO',
            'card_alt' => 'QSLカード',
            'confirmed_text' => '受領は確認済みです。',
            'uploaded_text' => '返信用のQSLカードがアップロードされました。',
            'uploaded_alt' => 'アップロードされたQSLカード',
            'upload_label' => 'ご自身のQSLカード（任意）',
            'file_choose' => 'ファイルを選択',
            'file_none' => 'ファイルが選択されていません',
            'btn_confirm' => '受領を確認する',
            'btn_upload' => 'カードをアップロード',
            'btn_back_templates' => 'メールテンプレートに戻る',
            'err_invalid_link' => 'この確認リンクは無効です。',
            'notice_confirmed' => '受領を確認しました。ありがとうございます。',
            'notice_preview' => '確認ページのプレビュー（閲覧のみ：送信・アップロード・Wavelog の更新は行われません）。',
            'notice_preview_post' => 'プレビューモード：データは保存されず、ファイルもアップロードされず、Wavelog へも送信されませんでした。',
            'err_upload_too_large' => 'ファイルサイズが 8 MB を超えています。',
            'err_upload_format' => 'PNG、JPEG、または WebP 形式の画像をアップロードしてください。',
            'err_upload_invalid_image' => 'アップロードされたファイルは有効な画像ではありません。',
            'drop_hint' => 'または画像をここにドロップ',
            'nocard_title' => 'QSLカードが選択されていません',
            'nocard_text' => 'QSLカードがアップロードされていません。代わりに、お住まいの地域やシャック、ご自身の素敵な写真をアップロードしませんか？',
            'nocard_upload' => '画像を選択',
            'nocard_confirm' => 'カードなしで確認する',
        ],
    ];

    public static function normalizeCode(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = strtolower(str_replace('_', '-', trim($raw)));
        if ($clean === '') {
            return null;
        }
        if (isset(self::LANGUAGES[$clean])) {
            return $clean;
        }
        if (isset(self::ALIASES[$clean])) {
            return self::ALIASES[$clean];
        }
        $primary = explode('-', $clean, 2)[0];
        if (isset(self::LANGUAGES[$primary])) {
            return $primary;
        }
        if (isset(self::ALIASES[$primary])) {
            return self::ALIASES[$primary];
        }
        return null;
    }

    public static function readAcceptLanguage(?string $explicitHeader = null): ?string
    {
        if ($explicitHeader !== null) {
            return $explicitHeader;
        }
        foreach (['HTTP_ACCEPT_LANGUAGE', 'REDIRECT_HTTP_ACCEPT_LANGUAGE'] as $key) {
            if (!empty($_SERVER[$key]) && is_string($_SERVER[$key])) {
                return $_SERVER[$key];
            }
        }
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $name => $value) {
                    if (strtolower((string) $name) === 'accept-language' && is_string($value) && trim($value) !== '') {
                        return $value;
                    }
                }
            }
        }
        return null;
    }

    public static function resolve(?string $requested, ?string $acceptLanguage): string
    {
        $explicit = self::normalizeCode($requested);
        if ($explicit !== null) {
            return $explicit;
        }
        $fromHeader = self::fromAcceptLanguage($acceptLanguage);
        return $fromHeader ?? self::DEFAULT_LANG;
    }

    public static function fromAcceptLanguage(?string $header): ?string
    {
        if ($header === null || trim($header) === '') {
            return null;
        }
        $candidates = [];
        $index = 0;
        foreach (explode(',', $header) as $part) {
            $segments = array_map('trim', explode(';', trim($part)));
            $tag = $segments[0] ?? '';
            if ($tag === '' || $tag === '*') {
                continue;
            }
            $q = 1.0;
            for ($i = 1, $len = count($segments); $i < $len; $i++) {
                if (preg_match('/^q\s*=\s*([0-9]+(?:\.[0-9]+)?)$/i', $segments[$i], $m) === 1) {
                    $q = (float) $m[1];
                }
            }
            if ($q <= 0.0) {
                continue;
            }
            $candidates[] = ['tag' => $tag, 'q' => $q, 'index' => $index++];
        }
        usort($candidates, static function (array $a, array $b): int {
            if ($a['q'] === $b['q']) {
                return $a['index'] <=> $b['index'];
            }
            return $b['q'] <=> $a['q'];
        });
        foreach ($candidates as $item) {
            $matched = self::normalizeCode($item['tag']);
            if ($matched !== null) {
                return $matched;
            }
        }
        return null;
    }

    /** @return array{code:string,html_lang:string,dir:string,label:string} */
    public static function languageMeta(string $lang): array
    {
        return self::LANGUAGES[$lang] ?? self::LANGUAGES[self::DEFAULT_LANG];
    }

    /** @return array<string, string> */
    public static function messages(string $lang): array
    {
        return self::MESSAGES[$lang] ?? self::MESSAGES[self::DEFAULT_LANG];
    }
}
