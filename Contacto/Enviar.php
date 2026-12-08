<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

header('Content-Type: application/json; charset=utf-8');

function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function postString(string $key): ?string
{
    return isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : null;
}

function requiredEnvironmentValue(string $key): ?string
{
    $value = getenv($key);
    return $value === false || trim($value) === '' ? null : trim($value);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['ok' => false, 'message' => 'Método no permitido.']);
}

if ((postString('website') ?? '') !== '') {
    respond(400, ['ok' => false, 'message' => 'No se pudo enviar tu consulta.']);
}

$name = postString('nombre');
$email = postString('email');
$phone = postString('whatsapp') ?? '';
$message = postString('motivo');
$category = postString('tipo_consulta');

$allowedCategories = [
    'Proyecto o desarrollo',
    'Oportunidad laboral',
    'Colaboración',
    'Consulta general',
];

if (
    $name === null || $name === '' || strlen($name) > 100 ||
    preg_match('/[\r\n\x00-\x1F\x7F]/', $name) ||
    $email === null || strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) ||
    $message === null || $message === '' || strlen($message) > 5000 ||
    $category === null || !in_array($category, $allowedCategories, true) ||
    ($phone !== '' && (strlen($phone) > 30 || !preg_match('/^[0-9+()\s.-]{6,30}$/', $phone)))
) {
    respond(422, ['ok' => false, 'message' => 'Revisá los datos e intentá nuevamente.']);
}

$smtpHost = requiredEnvironmentValue('CONTACT_SMTP_HOST');
$smtpPortValue = requiredEnvironmentValue('CONTACT_SMTP_PORT');
$smtpUsername = requiredEnvironmentValue('CONTACT_SMTP_USERNAME');
$smtpPassword = requiredEnvironmentValue('CONTACT_SMTP_PASSWORD');
$smtpEncryption = requiredEnvironmentValue('CONTACT_SMTP_ENCRYPTION');
$fromEmail = requiredEnvironmentValue('CONTACT_FROM_EMAIL');
$toEmail = requiredEnvironmentValue('CONTACT_TO_EMAIL');

if (
    $smtpHost === null || $smtpPortValue === null || $smtpUsername === null ||
    $smtpPassword === null || $smtpEncryption === null ||
    $fromEmail === null || $toEmail === null ||
    !ctype_digit($smtpPortValue) || (int)$smtpPortValue < 1 || (int)$smtpPortValue > 65535 ||
    !in_array(strtolower($smtpEncryption), ['tls', 'ssl'], true) ||
    !filter_var($fromEmail, FILTER_VALIDATE_EMAIL) ||
    !filter_var($toEmail, FILTER_VALIDATE_EMAIL)
) {
    error_log('Contact form is missing valid SMTP environment configuration.');
    respond(503, ['ok' => false, 'message' => 'El envío todavía no está configurado. Escribime directamente a garassi@gmail.com.']);
}

$projectRoot = dirname(__DIR__);
$autoloadPath = $projectRoot . '/vendor/autoload.php';
$databaseConfigPath = dirname(__DIR__, 2) . '/portfolio03/contacto/conexion.php';

if (!is_file($autoloadPath) || !is_file($databaseConfigPath) || !class_exists('mysqli')) {
    error_log('Contact form dependencies or database configuration are unavailable.');
    respond(503, ['ok' => false, 'message' => 'El formulario no está disponible en este momento. Escribime directamente a garassi@gmail.com.']);
}

require_once $autoloadPath;
if (!class_exists(PHPMailer::class)) {
    error_log('PHPMailer is not available through Composer autoload.');
    respond(503, ['ok' => false, 'message' => 'El formulario no está disponible en este momento. Escribime directamente a garassi@gmail.com.']);
}

mysqli_report(MYSQLI_REPORT_OFF);
require_once $databaseConfigPath;

if (!isset($conexion) || !($conexion instanceof mysqli)) {
    error_log('The legacy database connector did not provide a MySQLi connection.');
    respond(503, ['ok' => false, 'message' => 'El formulario no está disponible en este momento. Escribime directamente a garassi@gmail.com.']);
}

if (!$conexion->set_charset('utf8mb4') || !$conexion->begin_transaction()) {
    error_log('Could not initialize the contact database transaction.');
    respond(500, ['ok' => false, 'message' => 'No se pudo enviar tu consulta. Probá de nuevo o escribime por correo.']);
}

$statement = $conexion->prepare(
    'INSERT INTO contacto (fecha, nombre, email, motivo, tipo_consulta, whatsapp) VALUES (NOW(), ?, ?, ?, ?, ?)'
);

if ($statement === false) {
    $conexion->rollback();
    error_log('Could not prepare the contact insert statement.');
    respond(500, ['ok' => false, 'message' => 'No se pudo enviar tu consulta. Probá de nuevo o escribime por correo.']);
}

$storedPhone = $phone === '' ? null : $phone;
if (!$statement->bind_param('sssss', $name, $email, $message, $category, $storedPhone)) {
    $statement->close();
    $conexion->rollback();
    error_log('Could not bind the contact message fields.');
    respond(500, ['ok' => false, 'message' => 'No se pudo enviar tu consulta. Probá de nuevo o escribime por correo.']);
}

if (!$statement->execute()) {
    $statement->close();
    $conexion->rollback();
    error_log('Could not save a contact message.');
    respond(500, ['ok' => false, 'message' => 'No se pudo enviar tu consulta. Probá de nuevo o escribime por correo.']);
}

$statement->close();

if (!$conexion->commit()) {
    $conexion->rollback();
    error_log('Could not commit the contact message to the database.');
    respond(500, ['ok' => false, 'message' => 'No se pudo guardar tu consulta. Probá de nuevo o escribime por correo.']);
}

try {
    $mailer = new PHPMailer(true);
    $mailer->isSMTP();
    $mailer->Host = $smtpHost;
    $mailer->SMTPAuth = true;
    $mailer->Username = $smtpUsername;
    $mailer->Password = $smtpPassword;
    $mailer->Port = (int)$smtpPortValue;
    $mailer->SMTPSecure = strtolower($smtpEncryption) === 'ssl'
        ? PHPMailer::ENCRYPTION_SMTPS
        : PHPMailer::ENCRYPTION_STARTTLS;
    $mailer->CharSet = 'UTF-8';
    $mailer->Timeout = 15;
    $mailer->setFrom($fromEmail, 'Portfolio Marcelo Garassino');
    $mailer->addAddress($toEmail);
    $mailer->addReplyTo($email, $name);
    $mailer->Subject = 'Nueva consulta del portfolio: ' . $category;
    $mailer->Body = implode("\n", [
        'Recibiste una nueva consulta desde el portfolio.',
        '',
        'Motivo: ' . $category,
        'Nombre: ' . $name,
        'Correo: ' . $email,
        'WhatsApp: ' . ($phone === '' ? 'No informado' : $phone),
        '',
        'Mensaje:',
        $message,
    ]);

    $mailer->send();
} catch (MailException $exception) {
    error_log('The contact notification email could not be sent: ' . $exception->getMessage());
    respond(502, [
        'ok' => false,
        'saved' => true,
        'message' => 'Tu consulta quedó guardada, pero no se pudo enviar el aviso. No hace falta que la envíes de nuevo. Si es urgente, escribime directamente a garassi@gmail.com.',
    ]);
}

respond(200, ['ok' => true, 'message' => '¡Gracias! Recibí tu mensaje y te responderé por correo.']);
