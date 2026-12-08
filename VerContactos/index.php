<?php
declare(strict_types=1);

const CONTACTS_PER_PAGE = 50;
const SESSION_IDLE_SECONDS = 1800;
const MAX_LOGIN_ATTEMPTS = 5;
const LOGIN_LOCK_SECONDS = 900;
const MIN_ADMIN_PASSWORD_LENGTH = 10;

function escapeHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$httpsValue = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
if (!in_array($httpsValue, ['on', '1'], true)) {
    header('Location: https://gara.ddns.net/Portfolio/portfolio05/VerContactos/', true, 302);
    exit;
}

$adminPassword = getenv('CONTACT_ADMIN_PASSWORD');
$configurationError = $adminPassword === false || strlen($adminPassword) < MIN_ADMIN_PASSWORD_LENGTH;
$configurationMessage = $adminPassword === false
    ? 'Apache no está recibiendo CONTACT_ADMIN_PASSWORD. Revisá que sea una variable del sistema y reiniciá Apache.'
    : 'CONTACT_ADMIN_PASSWORD está configurada, pero la contraseña debe tener al menos 10 caracteres.';
$sessionError = false;
$requestError = '';
$loginError = '';
$sessionNotice = '';
$isAuthenticated = false;
$csrfToken = '';

if ($configurationError) {
    http_response_code(503);
} else {
    session_name('portfolio_contacts_admin_v3');
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/'));
    $sessionCookiePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/') . '/';
    if ($sessionCookiePath === '/') {
        $sessionCookiePath = '/';
    }
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $sessionCookiePath,
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    if (!session_start()) {
        error_log('Could not start the private contacts session.');
        http_response_code(500);
        $sessionError = true;
    } else {
        if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        if (($_SESSION['authenticated'] ?? false) === true) {
            $lastActivity = $_SESSION['last_activity'] ?? null;
            if (!is_int($lastActivity) || $lastActivity < time() - SESSION_IDLE_SECONDS) {
                unset($_SESSION['authenticated'], $_SESSION['last_activity']);
                if (!session_regenerate_id(true)) {
                    error_log('Could not rotate an expired private contacts session.');
                    http_response_code(500);
                    $sessionError = true;
                } else {
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                    $sessionNotice = 'La sesión expiró. Iniciá sesión nuevamente.';
                }
            } else {
                $_SESSION['last_activity'] = time();
            }
        }

        $requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!$sessionError && $requestMethod === 'POST') {
            $submittedToken = $_POST['csrf_token'] ?? null;
            if (
                !is_string($submittedToken) ||
                !hash_equals($_SESSION['csrf_token'], $submittedToken)
            ) {
                http_response_code(400);
                $requestError = 'La solicitud no es válida. Recargá la página e intentá nuevamente.';
            } else {
                $action = $_POST['action'] ?? null;

                if ($action === 'login') {
                    $lockUntil = (int) ($_SESSION['login_lock_until'] ?? 0);
                    if ($lockUntil > time()) {
                        http_response_code(429);
                        $loginError = 'Demasiados intentos. Esperá unos minutos antes de volver a probar.';
                    } else {
                        unset($_SESSION['login_lock_until']);
                        $passwordAttempt = $_POST['password'] ?? null;

                        if (
                            is_string($passwordAttempt) &&
                            hash_equals($adminPassword, $passwordAttempt)
                        ) {
                            if (!session_regenerate_id(true)) {
                                error_log('Could not rotate the private contacts session after login.');
                                http_response_code(500);
                                $sessionError = true;
                            } else {
                                $_SESSION['authenticated'] = true;
                                $_SESSION['last_activity'] = time();
                                $_SESSION['failed_attempts'] = 0;
                                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                                header('Location: ./index.php', true, 303);
                                exit;
                            }
                        } else {
                            $_SESSION['failed_attempts'] = (int) ($_SESSION['failed_attempts'] ?? 0) + 1;
                            if ($_SESSION['failed_attempts'] >= MAX_LOGIN_ATTEMPTS) {
                                $_SESSION['failed_attempts'] = 0;
                                $_SESSION['login_lock_until'] = time() + LOGIN_LOCK_SECONDS;
                                http_response_code(429);
                                $loginError = 'Demasiados intentos. Esperá unos minutos antes de volver a probar.';
                            } else {
                                $loginError = 'La contraseña no es correcta.';
                            }
                        }
                    }
                } elseif ($action === 'logout') {
                    if (($_SESSION['authenticated'] ?? false) !== true) {
                        header('Location: ./index.php', true, 303);
                        exit;
                    }

                    unset($_SESSION['authenticated'], $_SESSION['last_activity']);
                    if (!session_regenerate_id(true)) {
                        error_log('Could not rotate the private contacts session after logout.');
                        http_response_code(500);
                        $sessionError = true;
                    } else {
                        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                        header('Location: ./index.php', true, 303);
                        exit;
                    }
                } else {
                    http_response_code(400);
                    $requestError = 'La acción solicitada no es válida.';
                }
            }
        } elseif (!$sessionError && $requestMethod !== 'GET') {
            header('Allow: GET, POST');
            http_response_code(405);
            $requestError = 'Método no permitido.';
        }

        if (!$sessionError) {
            $isAuthenticated = ($_SESSION['authenticated'] ?? false) === true;
            $csrfToken = $_SESSION['csrf_token'];
        }
    }
}

$contacts = [];
$totalRecords = 0;
$totalPages = 1;
$currentPage = 1;
$dataError = '';

if ($isAuthenticated && !$sessionError && $requestError === '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $pageValue = $_GET['page'] ?? '1';
    if (
        !is_string($pageValue) ||
        !ctype_digit($pageValue) ||
        strlen($pageValue) > 7 ||
        (int) $pageValue < 1
    ) {
        http_response_code(400);
        $dataError = 'El número de página no es válido.';
    } else {
        $currentPage = (int) $pageValue;
    }

    if ($dataError === '') {
        $databaseConfigPath = dirname(__DIR__, 2)
            . DIRECTORY_SEPARATOR . 'portfolio03'
            . DIRECTORY_SEPARATOR . 'contacto'
            . DIRECTORY_SEPARATOR . 'conexion.php';

        if (!is_file($databaseConfigPath) || !class_exists('mysqli')) {
            error_log('The private contacts database configuration is unavailable.');
            http_response_code(503);
            $dataError = 'No se pudo conectar con la base de datos. Intentá nuevamente más tarde.';
        } else {
            mysqli_report(MYSQLI_REPORT_OFF);
            require_once $databaseConfigPath;

            if (!isset($conexion) || !($conexion instanceof mysqli)) {
                error_log('The private contacts database connector did not provide a MySQLi connection.');
                http_response_code(503);
                $dataError = 'No se pudo conectar con la base de datos. Intentá nuevamente más tarde.';
            } elseif (!$conexion->set_charset('utf8mb4')) {
                error_log('Could not set the private contacts database connection charset.');
                http_response_code(500);
                $dataError = 'No se pudieron cargar los contactos. Intentá nuevamente más tarde.';
            } else {
                $countResult = $conexion->query('SELECT COUNT(*) FROM contacto');
                if (!($countResult instanceof mysqli_result)) {
                    error_log('Could not count private contact records.');
                    http_response_code(500);
                    $dataError = 'No se pudieron cargar los contactos. Intentá nuevamente más tarde.';
                } else {
                    $countRow = $countResult->fetch_row();
                    $countResult->free();

                    if (!is_array($countRow) || !isset($countRow[0])) {
                        error_log('The private contacts count query returned no result.');
                        http_response_code(500);
                        $dataError = 'No se pudieron cargar los contactos. Intentá nuevamente más tarde.';
                    } else {
                        $totalRecords = (int) $countRow[0];
                        $totalPages = max(1, (int) ceil($totalRecords / CONTACTS_PER_PAGE));

                        if ($currentPage > $totalPages) {
                            http_response_code(404);
                            $dataError = 'La página solicitada no existe.';
                        } else {
                            $offset = ($currentPage - 1) * CONTACTS_PER_PAGE;
                            $limit = CONTACTS_PER_PAGE;
                            $statement = $conexion->prepare(
                                'SELECT id, fecha, nombre, email, tipo_consulta, whatsapp, motivo
                                 FROM contacto
                                 ORDER BY fecha DESC, id DESC
                                 LIMIT ? OFFSET ?'
                            );

                            if (
                                $statement === false ||
                                !$statement->bind_param('ii', $limit, $offset) ||
                                !$statement->execute()
                            ) {
                                if ($statement instanceof mysqli_stmt) {
                                    $statement->close();
                                }
                                error_log('Could not query private contact records.');
                                http_response_code(500);
                                $dataError = 'No se pudieron cargar los contactos. Intentá nuevamente más tarde.';
                            } else {
                                $result = $statement->get_result();
                                if (!($result instanceof mysqli_result)) {
                                    error_log('Could not read the private contact query result.');
                                    http_response_code(500);
                                    $dataError = 'No se pudieron cargar los contactos. Intentá nuevamente más tarde.';
                                } else {
                                    while ($row = $result->fetch_assoc()) {
                                        $contacts[] = $row;
                                    }
                                    $result->free();
                                }
                                $statement->close();
                            }
                        }
                    }
                }
            }
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Contactos privados | Portfolio</title>
    <link rel="stylesheet" href="./VerContactos.css">
</head>
<body>
    <main class="admin-shell">
        <header class="page-header">
            <div>
                <p class="eyebrow">Área privada</p>
                <h1>Consultas recibidas</h1>
                <p class="intro">Registros guardados desde el formulario de contacto.</p>
            </div>
            <?php if ($isAuthenticated && !$sessionError): ?>
                <form action="./index.php" method="post">
                    <input type="hidden" name="action" value="logout">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                    <button class="button button-secondary" type="submit">Cerrar sesión</button>
                </form>
            <?php endif; ?>
        </header>

        <?php if ($configurationError): ?>
            <section class="panel notice" role="alert">
                <h2>Panel aún no habilitado</h2>
                <p><?= escapeHtml($configurationMessage) ?> No guardes la contraseña en el repositorio ni la compartas por el chat.</p>
            </section>
        <?php elseif ($sessionError): ?>
            <section class="panel notice" role="alert">
                <h2>No se pudo iniciar la sesión</h2>
                <p>Intentá nuevamente más tarde.</p>
            </section>
        <?php elseif (!$isAuthenticated): ?>
            <section class="panel login-panel" aria-labelledby="login-title">
                <h2 id="login-title">Ingresar</h2>
                <p>Esta pantalla contiene datos privados de contacto.</p>
                <?php if ($sessionNotice !== ''): ?>
                    <p class="notice-inline" role="status"><?= escapeHtml($sessionNotice) ?></p>
                <?php endif; ?>
                <?php if ($loginError !== ''): ?>
                    <p class="error-message" role="alert"><?= escapeHtml($loginError) ?></p>
                <?php endif; ?>
                <?php if ($requestError !== ''): ?>
                    <p class="error-message" role="alert"><?= escapeHtml($requestError) ?></p>
                <?php endif; ?>
                <form action="./index.php" method="post">
                    <input type="hidden" name="action" value="login">
                    <input type="hidden" name="csrf_token" value="<?= escapeHtml($csrfToken) ?>">
                    <label for="password">Contraseña de acceso</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" minlength="10" required>
                    <button class="button button-primary" type="submit">Ver contactos</button>
                </form>
            </section>
        <?php else: ?>
            <?php if ($requestError !== ''): ?>
                <p class="error-message" role="alert"><?= escapeHtml($requestError) ?></p>
            <?php endif; ?>
            <?php if ($dataError !== ''): ?>
                <section class="panel notice" role="alert">
                    <h2>No se pudieron mostrar los contactos</h2>
                    <p><?= escapeHtml($dataError) ?></p>
                </section>
            <?php else: ?>
                <section class="summary" aria-live="polite">
                    <p><strong><?= number_format($totalRecords, 0, ',', '.') ?></strong> consultas</p>
                    <p>Página <?= number_format($currentPage, 0, ',', '.') ?> de <?= number_format($totalPages, 0, ',', '.') ?></p>
                </section>

                <?php if ($contacts === []): ?>
                    <section class="panel empty-state">
                        <h2>Todavía no hay consultas</h2>
                        <p>Cuando alguien complete el formulario, el registro aparecerá aquí.</p>
                    </section>
                <?php else: ?>
                    <div class="table-wrap" role="region" aria-label="Registros de contacto" tabindex="0">
                        <table>
                            <thead>
                                <tr>
                                    <th scope="col">Fecha</th>
                                    <th scope="col">Nombre y correo</th>
                                    <th scope="col">Tipo</th>
                                    <th scope="col">WhatsApp</th>
                                    <th scope="col">Mensaje</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($contacts as $contact): ?>
                                    <tr>
                                        <td class="date-cell">
                                            <time datetime="<?= escapeHtml((string) $contact['fecha']) ?>"><?= escapeHtml((string) $contact['fecha']) ?></time>
                                            <span class="record-id">#<?= escapeHtml((string) $contact['id']) ?></span>
                                        </td>
                                        <td>
                                            <strong><?= escapeHtml((string) $contact['nombre']) ?></strong>
                                            <span class="contact-email"><?= escapeHtml((string) $contact['email']) ?></span>
                                        </td>
                                        <td><span class="type-badge"><?= escapeHtml((string) $contact['tipo_consulta']) ?></span></td>
                                        <td><?= escapeHtml((string) ($contact['whatsapp'] ?? '—')) ?></td>
                                        <td class="message-cell"><?= nl2br(escapeHtml((string) $contact['motivo'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($totalPages > 1): ?>
                        <nav class="pagination" aria-label="Paginación de contactos">
                            <?php if ($currentPage > 1): ?>
                                <a class="button button-secondary" href="?page=<?= $currentPage - 1 ?>">Anterior</a>
                            <?php endif; ?>
                            <span>Página <?= number_format($currentPage, 0, ',', '.') ?> de <?= number_format($totalPages, 0, ',', '.') ?></span>
                            <?php if ($currentPage < $totalPages): ?>
                                <a class="button button-secondary" href="?page=<?= $currentPage + 1 ?>">Siguiente</a>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </main>
</body>
</html>
