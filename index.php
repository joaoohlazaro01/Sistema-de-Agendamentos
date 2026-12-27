<?php
declare(strict_types=1);

require __DIR__ . '/config.php';

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();
$pdo = db();

function ensure_schedule_schema(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS horarios_funcionamento (
            dia_semana TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            aberto TINYINT(1) NOT NULL DEFAULT 0,
            hora_inicio TIME NOT NULL DEFAULT '09:00:00',
            hora_fim TIME NOT NULL DEFAULT '18:00:00'
        ) ENGINE=InnoDB"
    );
    $pdo->exec(
        "INSERT IGNORE INTO horarios_funcionamento (dia_semana, aberto, hora_inicio, hora_fim) VALUES
         (1, 1, '09:00:00', '18:00:00'),
         (2, 1, '09:00:00', '18:00:00'),
         (3, 1, '09:00:00', '18:00:00'),
         (4, 1, '09:00:00', '18:00:00'),
         (5, 1, '09:00:00', '18:00:00'),
         (6, 1, '09:00:00', '18:00:00'),
         (7, 0, '09:00:00', '18:00:00')"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS recuperacoes_senha (
            usuario_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            codigo_hash VARCHAR(255) NOT NULL,
            expira_em DATETIME NOT NULL,
            tentativas TINYINT UNSIGNED NOT NULL DEFAULT 0,
            enviado_em DATETIME NOT NULL,
            inicio_janela DATETIME NOT NULL,
            envios_na_janela TINYINT UNSIGNED NOT NULL DEFAULT 0,
            CONSTRAINT fk_recuperacao_usuario FOREIGN KEY (usuario_id)
                REFERENCES usuarios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );
}

ensure_schedule_schema($pdo);

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function available_slots(PDO $pdo, string $date, int $duration): array
{
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $today = new DateTimeImmutable('today');
    if (!$day || $day->format('Y-m-d') !== $date || $day < $today || $day > $today->modify('+60 days')) {
        return [];
    }
    $scheduleQuery = $pdo->prepare(
        'SELECT aberto, hora_inicio, hora_fim FROM horarios_funcionamento WHERE dia_semana = ?'
    );
    $scheduleQuery->execute([(int) $day->format('N')]);
    $schedule = $scheduleQuery->fetch();
    if (!$schedule || !(int) $schedule['aberto']) {
        return [];
    }

    $query = $pdo->prepare(
        "SELECT data_hora, duracao_minutos FROM agendamentos
         WHERE DATE(data_hora) = ? AND status = 'confirmado'"
    );
    $query->execute([$date]);
    $booked = $query->fetchAll();

    $slots = [];
    $now = new DateTimeImmutable();
    $openingTime = substr($schedule['hora_inicio'], 0, 5);
    $closingTime = substr($schedule['hora_fim'], 0, 5);
    [$openingHour, $openingMinute] = array_map('intval', explode(':', $openingTime));
    [$closingHour, $closingMinute] = array_map('intval', explode(':', $closingTime));
    $openingMinuteOfDay = $openingHour * 60 + $openingMinute;
    $closingMinuteOfDay = $closingHour * 60 + $closingMinute;
    $closing = $day->setTime($closingHour, $closingMinute);
    for ($minute = $openingMinuteOfDay; $minute < $closingMinuteOfDay; $minute += 30) {
        $start = $day->setTime(intdiv($minute, 60), $minute % 60);
        $end = $start->modify('+' . $duration . ' minutes');
        if ($start <= $now || $end > $closing) {
            continue;
        }

        $overlap = false;
        foreach ($booked as $appointment) {
            $bookedStart = new DateTimeImmutable($appointment['data_hora']);
            $bookedEnd = $bookedStart->modify('+' . (int) $appointment['duracao_minutos'] . ' minutes');
            if ($start < $bookedEnd && $end > $bookedStart) {
                $overlap = true;
                break;
            }
        }
        if (!$overlap) {
            $slots[] = $start->format('H:i');
        }
    }
    return $slots;
}

if (isset($_GET['action']) && $_GET['action'] === 'slots') {
    header('Content-Type: application/json; charset=utf-8');
    $serviceId = filter_input(INPUT_GET, 'service', FILTER_VALIDATE_INT);
    $date = $_GET['date'] ?? '';
    if (!$serviceId || !is_string($date)) {
        http_response_code(400);
        echo json_encode(['error' => 'Selecione um serviço e uma data válidos.']);
        exit;
    }
    $statement = $pdo->prepare('SELECT duracao_minutos FROM servicos WHERE id = ? AND ativo = 1');
    $statement->execute([$serviceId]);
    $service = $statement->fetch();
    if (!$service) {
        http_response_code(404);
        echo json_encode(['error' => 'Serviço não encontrado.']);
        exit;
    }
    echo json_encode(['slots' => available_slots($pdo, $date, (int) $service['duracao_minutos'])]);
    exit;
}

$adminCount = (int) $pdo->query("SELECT COUNT(*) FROM usuarios WHERE perfil = 'admin'")->fetchColumn();
$page = (string) ($_GET['page'] ?? '');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'setup' && $adminCount === 0) {
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            $error = 'Informe nome, e-mail válido e senha com pelo menos 8 caracteres.';
            $page = 'setup';
        } else {
            $statement = $pdo->prepare(
                "INSERT INTO usuarios (nome, email, telefone, senha, perfil) VALUES (?, ?, '', ?, 'admin')"
            );
            try {
                $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            } catch (PDOException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }
                $error = 'Este e-mail já está cadastrado.';
                $page = 'setup';
            }
            if ($error === '') {
                set_flash('Conta administrativa criada. Faça login para continuar.');
                redirect_to('index.php?page=login');
            }
        }
    } elseif ($action === 'register') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $phone === '' || strlen($password) < 8) {
            $error = 'Preencha todos os campos e use uma senha com pelo menos 8 caracteres.';
            $page = 'register';
        } else {
            $statement = $pdo->prepare(
                "INSERT INTO usuarios (nome, email, telefone, senha, perfil) VALUES (?, ?, ?, ?, 'cliente')"
            );
            try {
                $statement->execute([$name, $email, $phone, password_hash($password, PASSWORD_DEFAULT)]);
            } catch (PDOException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }
                $error = 'Este e-mail já está cadastrado.';
                $page = 'register';
            }
            if ($error === '') {
                session_regenerate_id(true);
                $_SESSION['user'] = [
                    'id' => (int) $pdo->lastInsertId(),
                    'name' => $name,
                    'email' => $email,
                    'role' => 'cliente',
                ];
                set_flash('Cadastro realizado. Escolha um serviço para agendar.');
                redirect_to('index.php');
            }
        }
    } elseif ($action === 'login') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $statement = $pdo->prepare('SELECT id, nome, email, senha, perfil FROM usuarios WHERE email = ?');
        $statement->execute([$email]);
        $account = $statement->fetch();
        if (!$account || !password_verify((string) ($_POST['password'] ?? ''), $account['senha'])) {
            $error = 'E-mail ou senha incorretos.';
            $page = 'login';
        } else {
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id' => (int) $account['id'],
                'name' => $account['nome'],
                'email' => $account['email'],
                'role' => $account['perfil'],
            ];
            redirect_to('index.php');
        }
    } elseif ($action === 'request_reset') {
        $enteredEmail = trim((string) ($_POST['email'] ?? ''));
        $email = strtolower($enteredEmail);
        $page = 'forgot';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Informe um e-mail válido.';
        } elseif (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            $_SESSION['password_reset_email'] = $enteredEmail;
            $error = 'A dependência de envio de e-mail não foi instalada. Execute composer install na pasta do projeto.';
        } elseif (
            MAIL_HOST === '' ||
            MAIL_USERNAME === '' ||
            MAIL_PASSWORD === '' ||
            MAIL_FROM_ADDRESS === ''
        ) {
            $_SESSION['password_reset_email'] = $enteredEmail;
            $error = 'O envio de e-mail ainda não está configurado. Copie mail.config.example.php para mail.config.local.php e informe os dados do SMTP.';
        } else {
            $_SESSION['password_reset_email'] = $enteredEmail;
            $statement = $pdo->prepare('SELECT id, nome, email FROM usuarios WHERE email = ?');
            $statement->execute([$email]);
            $account = $statement->fetch();
            if ($account) {
                $now = new DateTimeImmutable();
                $nowString = $now->format('Y-m-d H:i:s');
                $pdo->beginTransaction();
                $createReset = $pdo->prepare(
                    "INSERT IGNORE INTO recuperacoes_senha
                     (usuario_id, codigo_hash, expira_em, tentativas, enviado_em, inicio_janela, envios_na_janela)
                     VALUES (?, '', '1970-01-01 00:00:00', 0, '1970-01-01 00:00:00', '1970-01-01 00:00:00', 0)"
                );
                $createReset->execute([$account['id']]);
                $lockReset = $pdo->prepare('SELECT * FROM recuperacoes_senha WHERE usuario_id = ? FOR UPDATE');
                $lockReset->execute([$account['id']]);
                $reset = $lockReset->fetch();
                $lastSent = new DateTimeImmutable($reset['enviado_em']);
                $windowStart = new DateTimeImmutable($reset['inicio_janela']);
                if ($lastSent > $now->modify('-60 seconds')) {
                    $pdo->rollBack();
                } else {
                    $windowExpired = $windowStart < $now->modify('-1 hour');
                    $sendCount = $windowExpired ? 0 : (int) $reset['envios_na_janela'];
                    if ($sendCount >= 3) {
                        $pdo->rollBack();
                    } else {
                        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                        $updateReset = $pdo->prepare(
                            'UPDATE recuperacoes_senha
                             SET codigo_hash = ?, expira_em = ?, tentativas = 0, enviado_em = ?,
                                 inicio_janela = ?, envios_na_janela = ?
                             WHERE usuario_id = ?'
                        );
                        $updateReset->execute([
                            password_hash($code, PASSWORD_DEFAULT),
                            $now->modify('+10 minutes')->format('Y-m-d H:i:s'),
                            $nowString,
                            $windowExpired ? $nowString : $reset['inicio_janela'],
                            $sendCount + 1,
                            $account['id'],
                        ]);
                        $pdo->commit();
                        try {
                            send_password_reset_email($enteredEmail, $account['nome'], $code);
                        } catch (RuntimeException $exception) {
                            error_log('Falha no envio de recuperação de senha: ' . $exception->getMessage());
                            $error = $exception->getMessage();
                        }
                    }
                }
            }
            if ($error === '') {
                set_flash('Se o e-mail estiver cadastrado, enviaremos um código de recuperação. Confira também a caixa de spam.');
                redirect_to('index.php?page=reset');
            }
        }
    } elseif ($action === 'reset_password') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $code = trim((string) ($_POST['code'] ?? ''));
        $newPassword = (string) ($_POST['password'] ?? '');
        $page = 'reset';
        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            !preg_match('/^\d{6}$/', $code) ||
            strlen($newPassword) < 8
        ) {
            $error = 'Informe o e-mail, o código de 6 dígitos e uma senha com pelo menos 8 caracteres.';
        } else {
            $accountQuery = $pdo->prepare('SELECT id FROM usuarios WHERE email = ?');
            $accountQuery->execute([$email]);
            $account = $accountQuery->fetch();
            if (!$account) {
                $error = 'Código inválido ou expirado. Solicite um novo código.';
            } else {
                $pdo->beginTransaction();
                $resetQuery = $pdo->prepare('SELECT * FROM recuperacoes_senha WHERE usuario_id = ? FOR UPDATE');
                $resetQuery->execute([$account['id']]);
                $reset = $resetQuery->fetch();
                if (!$reset || new DateTimeImmutable($reset['expira_em']) <= new DateTimeImmutable()) {
                    if ($reset) {
                        $deleteReset = $pdo->prepare('DELETE FROM recuperacoes_senha WHERE usuario_id = ?');
                        $deleteReset->execute([$account['id']]);
                    }
                    $pdo->commit();
                    $error = 'Código inválido ou expirado. Solicite um novo código.';
                } elseif ((int) $reset['tentativas'] >= 5) {
                    $deleteReset = $pdo->prepare('DELETE FROM recuperacoes_senha WHERE usuario_id = ?');
                    $deleteReset->execute([$account['id']]);
                    $pdo->commit();
                    $error = 'Código inválido ou expirado. Solicite um novo código.';
                } elseif (!password_verify($code, $reset['codigo_hash'])) {
                    $updateAttempts = $pdo->prepare(
                        'UPDATE recuperacoes_senha SET tentativas = tentativas + 1 WHERE usuario_id = ?'
                    );
                    $updateAttempts->execute([$account['id']]);
                    $pdo->commit();
                    $error = 'Código inválido ou expirado. Solicite um novo código.';
                } else {
                    $updatePassword = $pdo->prepare('UPDATE usuarios SET senha = ? WHERE id = ?');
                    $updatePassword->execute([password_hash($newPassword, PASSWORD_DEFAULT), $account['id']]);
                    $deleteReset = $pdo->prepare('DELETE FROM recuperacoes_senha WHERE usuario_id = ?');
                    $deleteReset->execute([$account['id']]);
                    $pdo->commit();
                    unset($_SESSION['user']);
                    unset($_SESSION['password_reset_email']);
                    session_regenerate_id(true);
                    set_flash('Senha redefinida. Entre com sua nova senha.');
                    redirect_to('index.php?page=login');
                }
            }
        }
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        redirect_to('index.php?page=login');
    } elseif ($action === 'book' && current_user() && current_user()['role'] === 'cliente') {
        $serviceId = filter_var($_POST['service'] ?? null, FILTER_VALIDATE_INT);
        $date = (string) ($_POST['date'] ?? '');
        $time = (string) ($_POST['time'] ?? '');
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $serviceStatement = $pdo->prepare('SELECT id, duracao_minutos FROM servicos WHERE id = ? AND ativo = 1');
        $serviceStatement->execute([$serviceId ?: 0]);
        $service = $serviceStatement->fetch();
        if (!$service || !preg_match('/^\d{2}:\d{2}$/', $time) || strlen($notes) > 500) {
            $error = 'Confira o serviço, o horário e as observações.';
        } else {
            $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $validSlots = available_slots($pdo, $date, (int) $service['duracao_minutos']);
            if (!$day || !in_array($time, $validSlots, true)) {
                $error = 'Esse horário não está mais disponível. Escolha outro.';
            } else {
                $pdo->beginTransaction();
                try {
                    $lockDay = $pdo->prepare('INSERT IGNORE INTO dias_agenda (dia) VALUES (?)');
                    $lockDay->execute([$date]);
                    $lockDay = $pdo->prepare('SELECT dia FROM dias_agenda WHERE dia = ? FOR UPDATE');
                    $lockDay->execute([$date]);
                    $validSlots = available_slots($pdo, $date, (int) $service['duracao_minutos']);
                    if (!in_array($time, $validSlots, true)) {
                        $pdo->rollBack();
                        $error = 'Esse horário acabou de ser ocupado. Escolha outro.';
                    } else {
                        $start = $date . ' ' . $time . ':00';
                        $statement = $pdo->prepare(
                            "INSERT INTO agendamentos
                             (cliente_id, servico_id, data_hora, duracao_minutos, observacoes)
                             VALUES (?, ?, ?, ?, ?)"
                        );
                        $statement->execute([
                            current_user()['id'],
                            $service['id'],
                            $start,
                            $service['duracao_minutos'],
                            $notes,
                        ]);
                        $pdo->commit();
                        set_flash('Agendamento realizado com sucesso.');
                        redirect_to('index.php');
                    }
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
            }
        }
    } elseif ($action === 'cancel' && current_user()) {
        $id = filter_var($_POST['appointment_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id) {
            if (current_user()['role'] === 'admin') {
                $statement = $pdo->prepare(
                    "UPDATE agendamentos SET status = 'cancelado' WHERE id = ? AND status = 'confirmado'"
                );
                $statement->execute([$id]);
            } else {
                $statement = $pdo->prepare(
                    "UPDATE agendamentos SET status = 'cancelado'
                     WHERE id = ? AND cliente_id = ? AND status = 'confirmado' AND data_hora > NOW()"
                );
                $statement->execute([$id, current_user()['id']]);
            }
            set_flash($statement->rowCount() ? 'Agendamento cancelado.' : 'Não foi possível cancelar esse agendamento.', $statement->rowCount() ? 'success' : 'error');
        }
        redirect_to('index.php');
    } elseif ($action === 'complete' && current_user() && current_user()['role'] === 'admin') {
        $id = filter_var($_POST['appointment_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id) {
            $statement = $pdo->prepare(
                "UPDATE agendamentos SET status = 'concluido' WHERE id = ? AND status = 'confirmado'"
            );
            $statement->execute([$id]);
            set_flash($statement->rowCount() ? 'Atendimento marcado como concluído.' : 'Não foi possível atualizar esse agendamento.', $statement->rowCount() ? 'success' : 'error');
        }
        redirect_to('index.php');
    } elseif ($action === 'save_hours' && current_user() && current_user()['role'] === 'admin') {
        $submittedHours = $_POST['hours'] ?? null;
        $validatedHours = [];
        $scheduleError = '';
        if (!is_array($submittedHours)) {
            $scheduleError = 'Confira os horários informados.';
        } else {
            foreach (weekday_names() as $weekday => $weekdayName) {
                $row = $submittedHours[$weekday] ?? null;
                if (!is_array($row)) {
                    $scheduleError = 'Confira os horários de todos os dias.';
                    break;
                }
                $enabled = isset($row['enabled']) && $row['enabled'] === '1';
                $start = (string) ($row['start'] ?? '');
                $end = (string) ($row['end'] ?? '');
                if ($enabled && (
                    !preg_match('/^(?:[01]\d|2[0-3]):(?:00|30)$/', $start) ||
                    !preg_match('/^(?:[01]\d|2[0-3]):(?:00|30)$/', $end) ||
                    $start >= $end
                )) {
                    $scheduleError = 'Informe um intervalo válido, em blocos de 30 minutos, para ' . $weekdayName . '.';
                    break;
                }
                $validatedHours[$weekday] = [
                    'enabled' => $enabled ? 1 : 0,
                    'start' => $start,
                    'end' => $end,
                ];
            }
        }
        if ($scheduleError !== '') {
            $error = $scheduleError;
        } else {
            $pdo->beginTransaction();
            try {
                $updateHours = $pdo->prepare(
                    'UPDATE horarios_funcionamento
                     SET aberto = ?, hora_inicio = ?, hora_fim = ?
                     WHERE dia_semana = ?'
                );
                foreach ($validatedHours as $weekday => $hours) {
                    $updateHours->execute([
                        $hours['enabled'],
                        $hours['start'] . ':00',
                        $hours['end'] . ':00',
                        $weekday,
                    ]);
                }
                $pdo->commit();
                set_flash('Horários de funcionamento atualizados. Agendamentos já existentes foram mantidos.');
                redirect_to('index.php');
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }
    }
}

$user = current_user();
if ($user && $page !== 'setup') {
    $services = $pdo->query('SELECT * FROM servicos WHERE ativo = 1 ORDER BY id')->fetchAll();
    if ($user['role'] === 'admin') {
        $hours = $pdo->query('SELECT * FROM horarios_funcionamento ORDER BY dia_semana')->fetchAll();
        $hoursByDay = [];
        foreach ($hours as $dayHours) {
            $hoursByDay[(int) $dayHours['dia_semana']] = $dayHours;
        }
        $appointments = $pdo->query(
            "SELECT a.*, u.nome AS cliente_nome, u.email AS cliente_email, u.telefone,
                    s.nome AS servico_nome, s.preco_centavos
             FROM agendamentos a
             JOIN usuarios u ON u.id = a.cliente_id
             JOIN servicos s ON s.id = a.servico_id
             WHERE a.status = 'confirmado'
             ORDER BY a.data_hora"
        )->fetchAll();
        $clients = $pdo->query(
            "SELECT u.id, u.nome, u.email, u.telefone, COUNT(a.id) AS total_agendamentos
             FROM usuarios u LEFT JOIN agendamentos a ON a.cliente_id = u.id
             WHERE u.perfil = 'cliente'
             GROUP BY u.id ORDER BY u.nome"
        )->fetchAll();
        $monthStart = new DateTimeImmutable('first day of this month 00:00:00');
        $nextMonthStart = $monthStart->modify('+1 month');
        $chartStart = $monthStart->modify('-5 months');
        $dashboardStatement = $pdo->prepare(
            "SELECT
                SUM(CASE WHEN a.status = 'confirmado' AND a.data_hora >= ? THEN 1 ELSE 0 END) AS upcoming_count,
                SUM(CASE WHEN a.status = 'concluido' AND a.data_hora >= ? AND a.data_hora < ? THEN 1 ELSE 0 END) AS completed_month_count,
                COALESCE(SUM(CASE WHEN a.status = 'concluido' AND a.data_hora >= ? AND a.data_hora < ? THEN s.preco_centavos ELSE 0 END), 0) AS revenue_month
             FROM agendamentos a
             JOIN servicos s ON s.id = a.servico_id"
        );
        $dashboardStatement->execute([
            (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            $monthStart->format('Y-m-d H:i:s'),
            $nextMonthStart->format('Y-m-d H:i:s'),
            $monthStart->format('Y-m-d H:i:s'),
            $nextMonthStart->format('Y-m-d H:i:s'),
        ]);
        $dashboardSummary = $dashboardStatement->fetch();

        $revenueStatement = $pdo->prepare(
            "SELECT DATE_FORMAT(a.data_hora, '%Y-%m') AS month_key, SUM(s.preco_centavos) AS revenue
             FROM agendamentos a
             JOIN servicos s ON s.id = a.servico_id
             WHERE a.status = 'concluido' AND a.data_hora >= ? AND a.data_hora < ?
             GROUP BY month_key
             ORDER BY month_key"
        );
        $revenueStatement->execute([
            $chartStart->format('Y-m-d H:i:s'),
            $nextMonthStart->format('Y-m-d H:i:s'),
        ]);
        $monthNames = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
        $revenueByMonth = [];
        for ($offset = 0; $offset < 6; $offset++) {
            $month = $chartStart->modify('+' . $offset . ' months');
            $monthKey = $month->format('Y-m');
            $revenueByMonth[$monthKey] = [
                'label' => $monthNames[(int) $month->format('n') - 1],
                'year' => $month->format('Y'),
                'revenue' => 0,
            ];
        }
        foreach ($revenueStatement->fetchAll() as $monthlyRevenue) {
            $revenueByMonth[$monthlyRevenue['month_key']]['revenue'] = (int) $monthlyRevenue['revenue'];
        }
        $highestMonthlyRevenue = max(array_column($revenueByMonth, 'revenue')) ?: 1;

        $popularServices = $pdo->query(
            "SELECT s.nome, COUNT(*) AS booking_count
             FROM agendamentos a
             JOIN servicos s ON s.id = a.servico_id
             WHERE a.status IN ('confirmado', 'concluido')
             GROUP BY s.id, s.nome
             ORDER BY booking_count DESC, s.nome
             LIMIT 5"
        )->fetchAll();
        $mostPopularCount = $popularServices ? (int) $popularServices[0]['booking_count'] : 0;
    } else {
        $statement = $pdo->prepare(
            "SELECT a.*, s.nome AS servico_nome, s.preco_centavos
             FROM agendamentos a JOIN servicos s ON s.id = a.servico_id
             WHERE a.cliente_id = ? ORDER BY a.data_hora DESC"
        );
        $statement->execute([$user['id']]);
        $appointments = $statement->fetchAll();
    }
} elseif ($page === 'setup' && $adminCount > 0) {
    redirect_to('index.php?page=login');
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$maxDate = (new DateTimeImmutable('today'))->modify('+60 days')->format('Y-m-d');
$portfolioWorks = [
    [
        'image' => 'img/alongamento em gel.jpeg',
        'name' => 'Alongamento molde F1',
        'description' => 'Alongamento em gel para dar mais comprimento às unhas, com acabamento delicado e decorado.',
    ],
    [
        'image' => 'img/manutenção molde F1.jpeg',
        'name' => 'Manutenção molde F1',
        'description' => 'Manutenção do alongamento para renovar o acabamento e manter as unhas bonitas.',
    ],
    [
        'image' => 'img/postiça realista.jpeg',
        'name' => 'Postiça realista',
        'description' => 'Unhas postiças com aparência natural, francesinha e detalhes delicados.',
    ],
    [
        'image' => 'img/brindagem+esmaltação em gel.jpeg',
        'name' => 'Blindagem + esmaltação em gel',
        'description' => 'Blindagem das unhas naturais com esmaltação em gel e decoração.',
    ],
    [
        'image' => 'img/pedicure tradicional.jpeg',
        'name' => 'Pedicure tradicional',
        'description' => 'Cuidado dos pés e esmaltação tradicional para um acabamento clássico.',
    ],
    [
        'image' => 'img/pedicure em gel.jpeg',
        'name' => 'Pedicure com esmaltação em gel',
        'description' => 'Pedicure com esmaltação em gel, brilho intenso e maior durabilidade.',
    ],
];
?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#fff9fb">
  <title>Gabryelly Silva — Agendamentos</title>
  <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<header class="topbar">
  <div class="topbar-inner">
    <a class="brand" href="index.php"><span class="brand-mark">G</span><span><strong>Ateliê da Gaby</strong><small>Unhas & cuidado</small></span></a>
  <?php if ($user): ?>
    <nav class="main-nav" aria-label="Navegação principal">
      <?php if ($user['role'] === 'admin'): ?>
        <button class="nav-link active" type="button" data-nav-tab="agenda">Agenda</button>
        <button class="nav-link" type="button" data-nav-tab="clients">Clientes</button>
        <button class="nav-link" type="button" data-nav-tab="services">Serviços</button>
        <button class="nav-link" type="button" data-nav-tab="hours">Horários</button>
      <?php else: ?>
        <a class="nav-link" href="#portfolio">Trabalhos</a>
        <a class="nav-link" href="#booking-form">Agendar</a>
        <a class="nav-link" href="#my-appointments">Meus horários</a>
      <?php endif; ?>
    </nav>
    <div class="account">
      <span class="account-avatar" aria-hidden="true"><?= h(mb_strtoupper(mb_substr($user['name'], 0, 1))) ?></span>
      <span class="account-name"><?= h($user['name']) ?><small><?= $user['role'] === 'admin' ? 'Administração' : 'Minha conta' ?></small></span>
      <form method="post" action="index.php">
        <?= csrf_field() ?><input type="hidden" name="action" value="logout">
        <button class="logout-button" type="submit">Sair <span aria-hidden="true">↗</span></button>
      </form>
    </div>
  <?php endif; ?>
  </div>
</header>

<main class="container">
<?php if ($flash): ?>
  <div class="notice <?= h($flash['type']) ?>" role="status"><?= h($flash['message']) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
  <div class="notice error" role="alert"><?= h($error) ?></div>
<?php endif; ?>

<?php if (!$user): ?>
  <?php if ($page === 'setup' && $adminCount === 0): ?>
    <section class="auth-card">
      <p class="eyebrow">Primeiro acesso</p><h1>Crie sua conta administrativa</h1>
      <p class="muted">Esta etapa aparece apenas enquanto não houver uma conta de administração.</p>
      <form method="post" class="form-stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="setup">
        <label>Nome<input name="name" autocomplete="name" required value="<?= h($_POST['name'] ?? '') ?>"></label>
        <label>E-mail<input type="email" name="email" autocomplete="email" required value="<?= h($_POST['email'] ?? '') ?>"></label>
        <label>Senha (mínimo 8 caracteres)<input type="password" name="password" autocomplete="new-password" minlength="8" required></label>
        <button class="button primary" type="submit">Criar conta admin</button>
      </form>
      <p class="auth-link"><a href="index.php?page=login">Voltar ao login</a></p>
    </section>
  <?php elseif ($page === 'forgot'): ?>
    <section class="auth-card">
      <p class="eyebrow">Recuperação de acesso</p><h1>Esqueceu a senha?</h1>
      <p class="muted">Informe o e-mail da sua conta. Se ele estiver cadastrado, enviaremos um código de 6 dígitos.</p>
      <form method="post" class="form-stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="request_reset">
        <label>E-mail<input type="email" name="email" autocomplete="email" required value="<?= h($_POST['email'] ?? '') ?>"></label>
        <button class="button primary" type="submit">Enviar código</button>
      </form>
      <p class="auth-link"><a href="index.php?page=login">Voltar ao login</a></p>
    </section>
  <?php elseif ($page === 'reset'): ?>
    <section class="auth-card">
      <p class="eyebrow">Código de verificação</p><h1>Crie uma nova senha</h1>
      <p class="muted">Digite o código recebido por e-mail. Ele vale por 10 minutos e pode ser usado uma única vez.</p>
      <form method="post" class="form-stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="reset_password">
        <label>E-mail<input type="email" name="email" autocomplete="email" required value="<?= h($_POST['email'] ?? ($_SESSION['password_reset_email'] ?? '')) ?>"></label>
        <label>Código de 6 dígitos<input type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required value="<?= h($_POST['code'] ?? '') ?>"></label>
        <label>Nova senha (mínimo 8 caracteres)<input type="password" name="password" autocomplete="new-password" minlength="8" required></label>
        <button class="button primary" type="submit">Redefinir senha</button>
      </form>
      <p class="auth-link">Não recebeu? <a href="index.php?page=forgot">Solicitar outro código</a></p>
      <p class="auth-link"><a href="index.php?page=login">Voltar ao login</a></p>
    </section>
  <?php elseif ($page === 'register'): ?>
    <section class="auth-card">
      <p class="eyebrow">Boas-vindas</p><h1>Crie sua conta</h1>
      <p class="muted">Cadastre-se para reservar e acompanhar seus horários.</p>
      <form method="post" class="form-stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="register">
        <label>Nome completo<input name="name" autocomplete="name" required value="<?= h($_POST['name'] ?? '') ?>"></label>
        <label>E-mail<input type="email" name="email" autocomplete="email" required value="<?= h($_POST['email'] ?? '') ?>"></label>
        <label>Telefone<input type="tel" name="phone" autocomplete="tel" required value="<?= h($_POST['phone'] ?? '') ?>"></label>
        <label>Senha (mínimo 8 caracteres)<input type="password" name="password" autocomplete="new-password" minlength="8" required></label>
        <button class="button primary" type="submit">Cadastrar</button>
      </form>
      <p class="auth-link">Já tem conta? <a href="index.php?page=login">Entrar</a></p>
    </section>
  <?php else: ?>
    <section class="auth-card">
      <p class="eyebrow">Agende seu momento</p><h1>Bem-vinda ao Ateliê da Gaby</h1>
      <p class="muted">Entre para reservar seu horário e acompanhar seus agendamentos.</p>
      <form method="post" class="form-stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="login">
        <label>E-mail<input type="email" name="email" autocomplete="email" required value="<?= h($_POST['email'] ?? '') ?>"></label>
        <label>Senha<input type="password" name="password" autocomplete="current-password" required></label>
        <button class="button primary" type="submit">Entrar</button>
      </form>
      <p class="auth-link"><a href="index.php?page=forgot">Esqueceu a senha?</a></p>
      <p class="auth-link">Ainda não tem conta? <a href="index.php?page=register">Cadastre-se</a></p>
      <?php if ($adminCount === 0): ?><p class="auth-link"><a href="index.php?page=setup">Configurar acesso administrativo</a></p><?php endif; ?>
    </section>
  <?php endif; ?>

<?php elseif ($user['role'] === 'admin'): ?>
  <section class="welcome">
    <p class="eyebrow">Painel administrativo</p><h1>Agenda do Ateliê da Gabryelly Silva</h1>
    <p class="muted">Acompanhe o movimento, os resultados e os serviços mais procurados.</p>
  </section>
  <nav class="tabs" aria-label="Painel administrativo">
    <button class="tab active" type="button" data-tab="overview">Visão geral</button>
    <button class="tab" type="button" data-tab="agenda">Agendamentos <span><?= count($appointments) ?></span></button>
    <button class="tab" type="button" data-tab="clients">Clientes <span><?= count($clients) ?></span></button>
    <button class="tab" type="button" data-tab="services">Serviços <span><?= count($services) ?></span></button>
    <button class="tab" type="button" data-tab="hours">Horários</button>
  </nav>
  <section class="tab-panel active" id="tab-overview">
    <div class="dashboard-metrics">
      <article class="metric-card">
        <p>Faturamento realizado no mês</p>
        <strong><?= h(money((int) $dashboardSummary['revenue_month'])) ?></strong>
        <span>Atendimentos concluídos</span>
      </article>
      <article class="metric-card">
        <p>Próximos agendamentos</p>
        <strong><?= (int) $dashboardSummary['upcoming_count'] ?></strong>
        <span>Reservas confirmadas futuras</span>
      </article>
      <article class="metric-card">
        <p>Concluídos neste mês</p>
        <strong><?= (int) $dashboardSummary['completed_month_count'] ?></strong>
        <span>Atendimentos finalizados</span>
      </article>
      <article class="metric-card">
        <p>Clientes cadastradas</p>
        <strong><?= count($clients) ?></strong>
        <span>Na base do ateliê</span>
      </article>
    </div>
    <div class="dashboard-charts">
      <section class="chart-card">
        <div class="section-heading">
          <div><p class="eyebrow">Últimos seis meses</p><h2>Faturamento</h2></div>
        </div>
        <div class="revenue-chart" role="img" aria-label="Faturamento mensal estimado nos últimos seis meses">
          <?php foreach ($revenueByMonth as $month): $barHeight = (int) round($month['revenue'] / $highestMonthlyRevenue * 100); ?>
            <div class="revenue-column">
              <span class="chart-value"><?= h(money((int) $month['revenue'])) ?></span>
              <div class="revenue-track"><span class="revenue-bar" style="height:<?= $barHeight ?>%"></span></div>
              <span class="chart-month"><?= h($month['label']) ?><small><?= h($month['year']) ?></small></span>
            </div>
          <?php endforeach; ?>
        </div>
        <p class="chart-note">Estimativa com base nos serviços concluídos e nos preços atuais do catálogo.</p>
      </section>
      <section class="chart-card">
        <div class="section-heading">
          <div><p class="eyebrow">Agendamentos não cancelados</p><h2>Serviços mais procurados</h2></div>
        </div>
        <?php if ($popularServices): ?>
          <div class="popular-services">
            <?php foreach ($popularServices as $service): $bookingCount = (int) $service['booking_count']; ?>
              <div class="popular-service">
                <div class="popular-service-label"><strong><?= h($service['nome']) ?></strong><span><?= $bookingCount ?> <?= $bookingCount === 1 ? 'agendamento' : 'agendamentos' ?></span></div>
                <div class="popular-track" role="img" aria-label="<?= h($service['nome'] . ': ' . $bookingCount . ' agendamentos') ?>">
                  <span class="popular-bar" style="width:<?= (int) round($bookingCount / $mostPopularCount * 100) ?>%"></span>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <p class="empty">Os serviços mais procurados aparecerão aqui após os primeiros agendamentos.</p>
        <?php endif; ?>
      </section>
    </div>
    <p class="chart-note">Valores estimados pelo preço atual do catálogo; o sistema não registra alterações de preço feitas após um atendimento.</p>
    <button class="button primary" type="button" data-nav-tab="agenda">Ver agendamentos</button>
  </section>
  <section class="tab-panel" id="tab-agenda">
    <div class="section-heading"><div><p class="eyebrow">Próximos horários</p><h2>Agenda</h2></div></div>
    <div class="table-wrap"><table><thead><tr><th>Data e hora</th><th>Cliente</th><th>Serviço</th><th>Preferências de nail art</th><th>Duração</th><th></th></tr></thead><tbody>
    <?php foreach ($appointments as $appointment): ?>
      <tr>
        <td><?= h((new DateTimeImmutable($appointment['data_hora']))->format('d/m/Y · H:i')) ?></td>
        <td><strong><?= h($appointment['cliente_nome']) ?></strong><small class="cell-sub"><?= h($appointment['telefone']) ?> · <?= h($appointment['cliente_email']) ?></small></td>
        <td><?= h($appointment['servico_nome']) ?><small class="cell-sub"><?= h(money((int) $appointment['preco_centavos'])) ?></small></td>
        <td class="appointment-notes"><?= $appointment['observacoes'] !== '' ? h($appointment['observacoes']) : '<span class="cell-sub">Nenhuma preferência informada</span>' ?></td>
        <td><?= h(duration_label((int) $appointment['duracao_minutos'])) ?></td>
        <td class="actions">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="complete"><input type="hidden" name="appointment_id" value="<?= (int) $appointment['id'] ?>"><button class="button small secondary" type="submit">Concluir</button></form>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="appointment_id" value="<?= (int) $appointment['id'] ?>"><button class="button small quiet" type="submit">Cancelar</button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$appointments): ?><tr><td colspan="6" class="empty">Ainda não há agendamentos.</td></tr><?php endif; ?>
    </tbody></table></div>
  </section>
  <section class="tab-panel" id="tab-clients">
    <div class="section-heading"><div><p class="eyebrow">Relacionamento</p><h2>Clientes</h2></div></div>
    <div class="table-wrap"><table><thead><tr><th>Nome</th><th>E-mail</th><th>Telefone</th><th>Agendamentos</th></tr></thead><tbody>
    <?php foreach ($clients as $client): ?><tr><td><strong><?= h($client['nome']) ?></strong></td><td><?= h($client['email']) ?></td><td><?= h($client['telefone']) ?></td><td><?= (int) $client['total_agendamentos'] ?></td></tr><?php endforeach; ?>
    <?php if (!$clients): ?><tr><td colspan="4" class="empty">Nenhum cliente cadastrado.</td></tr><?php endif; ?>
    </tbody></table></div>
  </section>
  <section class="tab-panel" id="tab-services">
    <div class="section-heading"><div><p class="eyebrow">Catálogo</p><h2>Serviços e valores</h2></div></div>
    <div class="service-grid"><?php foreach ($services as $service): ?>
      <article class="service-card"><div class="service-icon">✳</div><h3><?= h($service['nome']) ?></h3><p><?= h(duration_label((int) $service['duracao_minutos'])) ?> <span>·</span> base</p><strong><?= h(money((int) $service['preco_centavos'])) ?></strong></article>
    <?php endforeach; ?></div>
    <p class="art-note">Os tempos são uma estimativa e podem variar conforme a nail art escolhida.</p>
  </section>
  <section class="tab-panel" id="tab-hours">
    <div class="section-heading"><div><p class="eyebrow">Disponibilidade semanal</p><h2>Horários de funcionamento</h2></div></div>
    <p class="muted schedule-help">Marque os dias de atendimento e escolha os horários. Os intervalos começam a cada 30 minutos e respeitam a duração de cada serviço.</p>
    <form method="post" class="hours-form">
      <?= csrf_field() ?><input type="hidden" name="action" value="save_hours">
      <?php foreach (weekday_names() as $weekday => $weekdayName): $dayHours = $hoursByDay[$weekday] ?? ['aberto' => 0, 'hora_inicio' => '09:00:00', 'hora_fim' => '18:00:00']; ?>
        <div class="hours-row">
          <label class="day-toggle"><input type="checkbox" name="hours[<?= $weekday ?>][enabled]" value="1" <?= (int) $dayHours['aberto'] ? 'checked' : '' ?>><span><?= h($weekdayName) ?></span></label>
          <label>Abre<input type="time" name="hours[<?= $weekday ?>][start]" step="1800" value="<?= h(substr($dayHours['hora_inicio'], 0, 5)) ?>"></label>
          <label>Fecha<input type="time" name="hours[<?= $weekday ?>][end]" step="1800" value="<?= h(substr($dayHours['hora_fim'], 0, 5)) ?>"></label>
        </div>
      <?php endforeach; ?>
      <p class="art-note">Alterar o funcionamento não cancela horários que já foram reservados.</p>
      <button class="button primary" type="submit">Salvar horários</button>
    </form>
  </section>

<?php else: ?>
  <section class="welcome">
    <p class="eyebrow">Seu momento de cuidado</p><h1>Olá, <?= h(explode(' ', $user['name'])[0]) ?> ✨</h1>
    <p class="muted">Escolha seu serviço e encontre um horário disponível.</p>
  </section>
  <section class="portfolio-section" id="portfolio">
    <div class="section-heading"><div><p class="eyebrow">Inspirações para você</p><h2>Trabalhos realizados</h2></div></div>
    <div class="portfolio-grid">
      <?php foreach ($portfolioWorks as $work): ?>
        <article class="portfolio-card">
          <img src="<?= h($work['image']) ?>" alt="<?= h('Trabalho de unhas: ' . $work['name']) ?>" loading="lazy">
          <div class="portfolio-card-content">
            <h3><?= h($work['name']) ?></h3>
            <p><?= h($work['description']) ?></p>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </section>
  <div class="client-layout">
    <section class="panel booking-panel">
      <div class="section-heading"><div><p class="eyebrow">Nova reserva</p><h2>Agendar atendimento</h2></div></div>
      <form method="post" class="form-stack" id="booking-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="book">
        <label>Serviço
          <select name="service" id="service-select" required>
            <option value="">Selecione um serviço</option>
            <?php foreach ($services as $service): ?>
              <option value="<?= (int) $service['id'] ?>" data-duration="<?= (int) $service['duracao_minutos'] ?>" <?= (string) ($_POST['service'] ?? '') === (string) $service['id'] ? 'selected' : '' ?>>
                <?= h($service['nome']) ?> · <?= h(money((int) $service['preco_centavos'])) ?> · <?= h(duration_label((int) $service['duracao_minutos'])) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </label>
        <div class="booking-date-field">
          <span class="field-label">Escolha uma data</span>
          <input type="hidden" name="date" id="date-select" value="<?= h((string) ($_POST['date'] ?? '')) ?>">
          <div class="calendar" id="booking-calendar" data-min="<?= h($today) ?>" data-max="<?= h($maxDate) ?>" aria-label="Calendário de agendamento">
            <div class="calendar-header"><button class="calendar-nav" type="button" data-month="-1" aria-label="Mês anterior">‹</button><strong id="calendar-month"></strong><button class="calendar-nav" type="button" data-month="1" aria-label="Próximo mês">›</button></div>
            <div class="calendar-grid calendar-weekdays" aria-hidden="true"><span>Seg</span><span>Ter</span><span>Qua</span><span>Qui</span><span>Sex</span><span>Sáb</span><span>Dom</span></div>
            <div class="calendar-grid" id="calendar-days" role="group" aria-label="Dias disponíveis"></div>
          </div>
          <p class="calendar-status" id="calendar-status" aria-live="polite">Selecione um serviço e depois clique no dia desejado.</p>
        </div>
        <div class="time-field">
          <span class="field-label">Horários do dia</span>
          <input type="hidden" name="time" id="time-select" value="<?= h((string) ($_POST['time'] ?? '')) ?>">
          <div class="slot-list" id="slot-list" role="group" aria-label="Horários disponíveis"></div>
          <p class="calendar-status" id="slot-status" aria-live="polite">Os horários disponíveis aparecerão após selecionar uma data.</p>
        </div>
        <label>Preferências de nail art <span class="optional">opcional</span><textarea name="notes" rows="3" maxlength="500" placeholder="Conte como gostaria que fossem suas unhas..."><?= h($_POST['notes'] ?? '') ?></textarea></label>
        <p class="art-note">A duração exibida é uma estimativa e pode variar conforme a nail art escolhida.</p>
        <button class="button primary" type="submit">Confirmar agendamento</button>
      </form>
    </section>
    <section class="panel" id="my-appointments">
      <div class="section-heading"><div><p class="eyebrow">Seus horários</p><h2>Meus agendamentos</h2></div></div>
      <div class="appointment-list">
      <?php foreach ($appointments as $appointment): ?>
        <article class="appointment-card">
          <div class="appointment-date"><strong><?= h((new DateTimeImmutable($appointment['data_hora']))->format('d')) ?></strong><span><?= h((new DateTimeImmutable($appointment['data_hora']))->format('M')) ?></span></div>
          <div class="appointment-details"><strong><?= h($appointment['servico_nome']) ?></strong><span><?= h((new DateTimeImmutable($appointment['data_hora']))->format('d/m/Y · H:i')) ?> · <?= h(duration_label((int) $appointment['duracao_minutos'])) ?></span><span><?= h(money((int) $appointment['preco_centavos'])) ?> · <?= h(ucfirst($appointment['status'])) ?></span></div>
          <?php if ($appointment['status'] === 'confirmado' && new DateTimeImmutable($appointment['data_hora']) > new DateTimeImmutable()): ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="appointment_id" value="<?= (int) $appointment['id'] ?>"><button class="button small quiet" type="submit">Cancelar</button></form>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
      <?php if (!$appointments): ?><p class="empty">Você ainda não tem agendamentos. Escolha um serviço para começar.</p><?php endif; ?>
      </div>
    </section>
  </div>
<?php endif; ?>
</main>
<footer class="footer">Gabryelly Silva<span>·</span> Cuide de você com carinho</footer>
<script src="assets/js/app.js" defer></script>
</body>
</html>
