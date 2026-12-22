<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Booth\Mail\GuestAccountPause;
use Photobooth\Booth\Mail\GuestMailAccounts;
use Photobooth\Booth\Mail\GuestMailAttempt;
use Photobooth\Booth\Mail\GuestMailFailover;
use Photobooth\Booth\Mail\MailCopies;
use Photobooth\Booth\Mode\LaptopMode;
use Photobooth\Booth\Mail\PhotoAttachments;
use Photobooth\Booth\Panel\Panel;
use Photobooth\Enum\FolderEnum;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\MailService;
use PHPMailer\PHPMailer\PHPMailer;

header('Content-Type: application/json');

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

checkCsrfOrFail($_POST);

// Booth (FSD FR-12c.13): „E-Mail aktivieren“ off, on the operator panel or in the admin panel.
if (!Panel::create($config)->mailAllowed()) {
    echo json_encode(['success' => false, 'error' => 'E-Mail ist gerade nicht möglich', 'code' => 'off']);
    exit();
}

// Simple per-session rate limiting to curb abuse (unauthenticated use)
$windowSeconds = 60; // 1 minute
$maxPerWindow  = 10; // max 10 requests per window
$now           = time();
if (!isset($_SESSION['sendpic']) || !is_array($_SESSION['sendpic'])) {
    $_SESSION['sendpic'] = ['count' => 0, 'window' => $now];
}
if (($now - ($_SESSION['sendpic']['window'] ?? 0)) > $windowSeconds) {
    $_SESSION['sendpic'] = ['count' => 0, 'window' => $now];
}
if (($_SESSION['sendpic']['count'] ?? 0) >= $maxPerWindow) {
    $data = [
        'success' => false,
        'error'   => 'Rate limit exceeded. Please wait a few minutes and try again.',
        'code'    => 'rate',
    ];
    $logger->info('message', LaptopMode::forLog($data));
    echo json_encode($data);
    exit();
}

// Split the comma-separated email addresses
$recipients = array_filter(array_map('trim', explode(',', (string) ($_POST['recipient'] ?? ''))));

// Validate email addresses (comma-separated); only commas or blanks count as no address (FSD §8e, FR-8e.4)
if (empty($recipients)) {
    $data = [
        'success' => false,
        'error' => 'E-Mail address is required',
        'code' => 'empty',
    ];
    $logger->info('message', LaptopMode::forLog($data));
    echo json_encode($data);
    exit();
}

// enforce reasonable recipient cap
$recipients = array_slice($recipients, 0, 10);
$invalidEmails = [];

// Check each email address
foreach ($recipients as $recipient) {
    if (!PHPMailer::validateAddress($recipient)) {
        $invalidEmails[] = $recipient;
    }
}

if (!empty($invalidEmails)) {
    $data = [
        'success' => false,
        'error' => 'Invalid email addresses: ' . implode(', ', $invalidEmails),
        'code' => 'invalid',
    ];
    $logger->info('message', LaptopMode::forLog($data));
    echo json_encode($data);
    exit();
}

if ($config['mail']['send_all_later']) {
    $mailService = MailService::getInstance();
    // Save each recipient to the database
    foreach ($recipients as $recipient) {
        $mailService->addRecipientToDatabase($recipient);
    }
    echo json_encode(['success' => true, 'saved' => true]);
    exit();
}

if (empty($_POST['image'])) {
    $data = [
        'success' => false,
        'error' => 'Image not defined',
        'code' => 'image',
    ];
    $logger->debug('message', LaptopMode::forLog($data));
    echo json_encode($data);
    exit();
}

$postImage = basename($_POST['image']);
if ($postImage === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $postImage)) {
    $data = [
        'success' => false,
        'error'   => 'Invalid image name',
        'code' => 'image',
    ];
    $logger->debug('message', LaptopMode::forLog($data));
    echo json_encode($data);
    exit();
}
$database = DatabaseManagerService::getInstance();
if (!$database->isInDB($postImage)) {
    $data = [
        'success' => false,
        'error' => 'Image not found in database',
        'code' => 'image',
    ];
    $logger->info('message', LaptopMode::forLog($data));
    echo json_encode($data);
    exit();
}

// Prepare the email subject and body content
$mailSubject = trim($config['mail']['subject']) !== ''
    ? $config['mail']['subject']
    : LanguageService::getInstance()->translate('mail:sendPicture:subject');

$mailText = trim($config['mail']['text']) !== ''
    ? $config['mail']['text']
    : LanguageService::getInstance()->translate('mail:sendPicture:text');

$path = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR;

// Booth (FSD §8d): the framed photo, then the original kept in data/tmp/ (FR-8d.1–8d.3).
$attachments = new PhotoAttachments(
    $postImage,
    FolderEnum::IMAGES->absolute(),
    FolderEnum::TEMP->absolute(),
    (bool) ($config['mail']['attach_original'] ?? true),
);
if ($attachments->originalMissing()) {
    $logger->warning('photo mail: original not readable, framed photo only', ['image' => $postImage]);
}

// Booth (FSD §8e, FR-8e.6): the send counts against the limit once it goes to the mail server,
// refused or not, and the session is released first, so a slow or silent mail server does not
// hold up the page's other requests (print state, print, a second page of this browser).
$_SESSION['sendpic']['count'] = ($_SESSION['sendpic']['count'] ?? 0) + 1;
session_write_close();

// Booth (FSD §8d, FR-8d.5–8d.8): pictures over 3000 px go as mail copies, made in advance
// from the dialog's opening; a run still going is waited for, a missing copy made now.
$root = dirname(__DIR__);
$copies = MailCopies::create($root);
$copies->prepare($postImage, $attachments->list(), true);
$mailFiles = array_map(fn (array $a): array => $copies->forMail($a), $attachments->list());
foreach ($copies->warnings() as $warning) {
    $logger->warning('photo mail: ' . $warning, ['image' => $postImage]);
}
if (glob($copies->dir() . '/*') !== []) {
    MailCopies::startBackground($root, 'sweep');
}

// Booth (FSD §8e, FR-8e.11–8e.15): each mail through upstream's account, and at once through the
// backup account when that one fails for a cause another account can help with.
$attempt = function (string $recipient, array $account, bool $quick) use ($config, $mailSubject, $mailText, $mailFiles, $path, $postImage, $logger): array {
    // A new PHPMailer object for each recipient and account
    $mail = new PHPMailer();
    $mail->setLanguage($config['ui']['language'], '../vendor/PHPMailer/language/');

    // Add the recipient to this email
    $mail->addAddress($recipient);

    // Email subject
    $mail->Subject = $mailSubject;

    // Email body content
    $mail->isHTML($config['mail']['is_html']);
    if ($config['mail']['is_html']) {
        if (isset($config['mail']['alt_text']) && empty($config['mail']['alt_text'])) {
            $mail->msgHTML($mailText);
        } else {
            $mail->Body = $mailText;
            $mail->AltBody = $config['mail']['alt_text'];
        }
    } else {
        $mail->Body = $mailText;
    }

    // Add attachments: the framed photo (as upstream), then the original (FSD §8d)
    foreach ($mailFiles as $i => [$file, $name]) {
        if ($mail->addAttachment($file, $name)) {
            continue;
        }
        if ($i > 0) {
            // FR-8d.2: the original could not be attached, send the framed photo only
            $logger->warning('photo mail: original not attached, framed photo only', ['image' => $postImage]);
            continue;
        }
        $data = [
            'success' => false,
            'error' => 'File error: ' . $path . $postImage,
            'code' => 'image',
        ];
        $logger->debug('message', LaptopMode::forLog($data));
        echo json_encode($data);
        exit();
    }

    /** @var array{host: string, port: int, secure: string, auth: bool, username: string, password: string, from: string} $account */
    return GuestMailAttempt::send($mail, $account, (string) $config['mail']['fromName'], $quick);
};
$failover = new GuestMailFailover(
    GuestMailAccounts::list($config['mail']),
    $attempt,
    GuestAccountPause::forBooth(),
    (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)),
    fn (): float => microtime(true),
);

foreach ($recipients as $recipient) {
    $sentVia = $failover->send($recipient);
    // FR-8e.15: the mail server's own words, at the level that is logged on every setting.
    foreach ($failover->failures() as $account => $failure) {
        $logger->error('photo mail: account failed', LaptopMode::forLog([
            'account' => $account,
            'cause' => $failure['kind'],
            'error' => $failure['error'],
            'sent_via' => $sentVia ?? 'none',
        ]));
    }
    if ($sentVia === null) {
        if (GuestMailAccounts::backupIncomplete($config['mail'])) {
            $logger->error('photo mail: backup account switched on but not complete (host, sender address)');
        }
        $data = [
            'success' => false,
            'error' => 'Failed to send email to ' . $recipient . '. Error: ' . implode('; ', array_column($failover->failures(), 'error')),
            'code' => 'send',
        ];
        $logger->debug('message', LaptopMode::forLog($data));
        echo json_encode($data);
        exit();
    }
}

// If all emails are sent successfully (counted before sending, FR-8e.6)
echo json_encode(['success' => true]);
exit();
