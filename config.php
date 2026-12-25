<?php
declare(strict_types=1);

date_default_timezone_set('America/Sao_Paulo');

const DB_HOST = '127.0.0.1';
const DB_NAME = 'nail_agendamentos';
const DB_USER = 'root';
const DB_PASSWORD = '';

$localMailConfigPath = __DIR__ . '/mail.config.local.php';
$localMailConfig = is_file($localMailConfigPath) ? require $localMailConfigPath : [];
if (!is_array($localMailConfig)) {
    throw new RuntimeException('mail.config.local.php precisa retornar um array de configurações.');
}
define('MAIL_HOST', (string) (getenv('MAIL_HOST') ?: ($localMailConfig['host'] ?? '')));
define('MAIL_PORT', (int) (getenv('MAIL_PORT') ?: ($localMailConfig['port'] ?? 587)));
define('MAIL_USERNAME', (string) (getenv('MAIL_USERNAME') ?: ($localMailConfig['username'] ?? '')));
define('MAIL_PASSWORD', (string) (getenv('MAIL_PASSWORD') ?: ($localMailConfig['password'] ?? '')));
define('MAIL_FROM_ADDRESS', (string) (getenv('MAIL_FROM_ADDRESS') ?: ($localMailConfig['from_address'] ?? '')));
define('MAIL_FROM_NAME', (string) (getenv('MAIL_FROM_NAME') ?: ($localMailConfig['from_name'] ?? 'Ateliê da Gaby')));

$composerAutoload = __DIR__ . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
}

function db(): PDO
{
    static $connection;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $connection = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASSWORD,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    return $connection;
}

function h(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $submitted = $_POST['csrf'] ?? '';
    if (!is_string($submitted) || !hash_equals(csrf_token(), $submitted)) {
        http_response_code(403);
        exit('Solicitação inválida. Atualize a página e tente novamente.');
    }
}

function service_catalog(): array
{
    return [
        ['Alongamento molde F1', 12000, 120],
        ['Manutenção molde F1', 8000, 90],
        ['Postiça realista', 6000, 90],
        ['Banho de gel', 7000, 60],
        ['Blindagem + esmaltação em gel', 9000, 90],
        ['Pedicure tradicional', 4000, 40],
        ['Manicure tradicional', 3500, 40],
        ['Mãos + pés tradicional', 7000, 90],
        ['Pedicure com esmaltação em gel', 4000, 40],
        ['Conserto de unha (por unha)', 800, 30],
    ];
}

function money(int $cents): string
{
    return 'R$ ' . number_format($cents / 100, 2, ',', '.');
}

function duration_label(int $minutes): string
{
    $hours = intdiv($minutes, 60);
    $remainder = $minutes % 60;
    if ($hours && $remainder) {
        return $hours . 'h' . str_pad((string) $remainder, 2, '0', STR_PAD_LEFT);
    }
    if ($hours) {
        return $hours . 'h';
    }
    return $minutes . ' min';
}

function redirect_to(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function set_flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function weekday_names(): array
{
    return [
        1 => 'Segunda-feira',
        2 => 'Terça-feira',
        3 => 'Quarta-feira',
        4 => 'Quinta-feira',
        5 => 'Sexta-feira',
        6 => 'Sábado',
        7 => 'Domingo',
    ];
}

function send_password_reset_email(string $email, string $name, string $code): void
{
    if (
        !class_exists(\PHPMailer\PHPMailer\PHPMailer::class) ||
        MAIL_HOST === '' ||
        MAIL_USERNAME === '' ||
        MAIL_PASSWORD === '' ||
        MAIL_FROM_ADDRESS === ''
    ) {
        throw new RuntimeException('Configure o PHPMailer e as variáveis SMTP para enviar códigos de recuperação.');
    }

    $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mailer->isSMTP();
    $mailer->Host = MAIL_HOST;
    $mailer->SMTPAuth = true;
    $mailer->Username = MAIL_USERNAME;
    $mailer->Password = MAIL_PASSWORD;
    $mailer->Port = MAIL_PORT;
    $mailer->SMTPSecure = MAIL_PORT === 465
        ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
        : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mailer->Timeout = 15;
    $mailer->CharSet = 'UTF-8';
    $mailer->setFrom(MAIL_FROM_ADDRESS, MAIL_FROM_NAME);
    $mailer->addAddress($email, $name);
    $mailer->isHTML(true);
    $mailer->Subject = 'Código para redefinir sua senha';
    $mailer->Body = '<p>Olá, ' . h($name) . '.</p>'
        . '<p>Use o código abaixo para criar uma nova senha:</p>'
        . '<p style="font-size:28px;font-weight:bold;letter-spacing:6px">' . h($code) . '</p>'
        . '<p>O código expira em 10 minutos e só pode ser usado uma vez. Se você não pediu a redefinição, ignore este e-mail.</p>';
    $mailer->AltBody = "Olá, {$name}.\nSeu código para redefinir a senha é {$code}.\n"
        . "Ele expira em 10 minutos e só pode ser usado uma vez.";

    try {
        $mailer->send();
    } catch (\PHPMailer\PHPMailer\Exception $exception) {
        $safeMessage = stripos($exception->getMessage(), 'authenticat') !== false
            ? 'O servidor SMTP recusou as credenciais. Confira o e-mail remetente e a senha de app.'
            : 'Não foi possível conectar ou enviar pelo SMTP. Confira servidor, porta e segurança TLS.';
        throw new RuntimeException($safeMessage, 0, $exception);
    }
}
