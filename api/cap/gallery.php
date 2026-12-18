<?php

declare(strict_types=1);

/*
 * PWE CAP - Gallery API
 *
 * GET  -> lista zdjęć z /doc/galeria (tylko główny katalog)
 * POST -> DODANIE zdjęć do galerii (limit PWE_GALLERY_MAX_TOTAL, po przekroczeniu
 *         wypadają najstarsze wg filemtime) oraz zastąpienie zawartości
 *         /doc/galeria/optimized wersjami 600x400 (z pola optimized[]) nowych zdjęć.
 *
 * POST (multipart/form-data, nagłówek X-PWE-API-Key):
 *   files[]            nowe zdjęcia (webp/jpg/png), kolejność = kolejność wysyłki
 *   optimized[]        wersje 600x400 WebP, po jednej do każdego files[] (ta sama kolejność)
 *                      (serwer nadaje nazwy galeria-YYYYMMDD-HHMMSS-NN.ext)
 *   changed_by_name    opcjonalnie, do maila
 *   changed_by_email   opcjonalnie, do maila
 *
 * Podfoldery inne niż optimized (mini/, zdjecia_wys_odw/) NIE są ruszane.
 * Zapis jest transakcyjny: staging, a przy błędzie pełne wycofanie.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, X-PWE-API-Key');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$wpLoad = dirname(__DIR__, 5) . '/wp-load.php';

if (is_file($wpLoad)) {
    require_once $wpLoad;
}

$root = defined('ABSPATH')
    ? rtrim((string) ABSPATH, '/\\') . DIRECTORY_SEPARATOR
    : rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\') . DIRECTORY_SEPARATOR;

if ($root === DIRECTORY_SEPARATOR || !is_dir($root)) {
    pwe_gallery_response([
        'status' => 'error',
        'message' => 'Nie udało się ustalić katalogu WordPress.',
    ], 500);
}

$galleryUrlPath = '/doc/galeria';
$galleryDir = $root . 'doc' . DIRECTORY_SEPARATOR . 'galeria';

/* Limity */
/*
 * Jedno żądanie niesie files[] + optimized[] (po tyle samo), a PHP domyślnie
 * przyjmuje max_file_uploads = 50 plików. Stąd 25 zdjęć na jedno dodanie.
 */
const PWE_GALLERY_MAX_FILES = 25;      // maks. nowych zdjęć w jednym żądaniu
const PWE_GALLERY_MAX_TOTAL = 40;      // maks. zdjęć w galerii (najstarsze wypadają)
const PWE_GALLERY_OPT_WIDTH = 600;
const PWE_GALLERY_OPT_HEIGHT = 400;
const PWE_GALLERY_OPT_MAX_KB = 300;
const PWE_GALLERY_MAX_KB = 1500;
const PWE_GALLERY_MAX_SIDE = 4000;
const PWE_GALLERY_MIN_SIDE = 100;

/* Rozszerzenia, które czyta findAllImages() - tyle usuwamy przy podmianie. */
$readableExtensions = ['jpeg', 'jpg', 'png', 'webp', 'svg'];

/* Rozszerzenia akceptowane w uploadzie. */
$allowedMime = [
    'png' => ['image/png'],
    'jpg' => ['image/jpeg', 'image/pjpeg'],
    'jpeg' => ['image/jpeg', 'image/pjpeg'],
    'webp' => ['image/webp'],
];

$notificationEmails = [
    'oliwia.ptasinska@warsawexpo.eu',
];

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');

if ($method === 'GET') {
    pwe_gallery_response([
        'status' => 'success',
        'limits' => [
            'max_files' => PWE_GALLERY_MAX_FILES,
            'max_kb' => PWE_GALLERY_MAX_KB,
        ],
        'files' => pwe_gallery_list($galleryDir, $galleryUrlPath, $readableExtensions),
        'checked_at' => gmdate('c'),
    ]);
}

if ($method !== 'POST') {
    pwe_gallery_response([
        'status' => 'error',
        'message' => 'Niedozwolona metoda.',
    ], 405);
}

/* ========================================================= */
/* AUTORYZACJA                                               */
/* ========================================================= */

$expectedKey = '';

if (defined('PWE_API_KEY_2')) {
    $expectedKey = (string) constant('PWE_API_KEY_2');
}

if ($expectedKey === '') {
    $envKey = getenv('PWE_API_KEY_2');

    if ($envKey !== false) {
        $expectedKey = (string) $envKey;
    }
}

$providedKey = (string) ($_SERVER['HTTP_X_PWE_API_KEY'] ?? '');

if (
    $expectedKey === '' ||
    $providedKey === '' ||
    !hash_equals($expectedKey, $providedKey)
) {
    pwe_gallery_response([
        'status' => 'error',
        'message' => 'Brak autoryzacji.',
    ], 401);
}

/* ========================================================= */
/* WALIDACJA                                                 */
/* ========================================================= */

if (empty($_FILES['files'])) {
    pwe_gallery_response([
        'status' => 'error',
        'message' => 'Brak plików. Pusta galeria nie zastąpi obecnej.',
    ], 422);
}

$files = pwe_gallery_normalize_files($_FILES['files']);

if (!$files) {
    pwe_gallery_response([
        'status' => 'error',
        'message' => 'Brak plików. Pusta galeria nie zastąpi obecnej.',
    ], 422);
}

if (count($files) > PWE_GALLERY_MAX_FILES) {
    pwe_gallery_response([
        'status' => 'error',
        'message' => 'Zbyt wiele plików: ' . count($files) .
            ', maksymalnie ' . PWE_GALLERY_MAX_FILES . '.',
    ], 422);
}

$prepared = [];
$errors = [];
$usedNames = [];

foreach ($files as $file) {

    $originalName = (string) ($file['name'] ?? '');
    $label = $originalName !== '' ? $originalName : '(bez nazwy)';

    if (!isset($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = $label . ': błąd uploadu (kod ' . (int) ($file['error'] ?? -1) . ').';
        continue;
    }

    $tmp = (string) ($file['tmp_name'] ?? '');

    if ($tmp === '' || !is_uploaded_file($tmp)) {
        $errors[] = $label . ': nieprawidłowy plik tymczasowy.';
        continue;
    }

    $name = pwe_gallery_safe_name($originalName);
    $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

    if ($name === '' || !isset($allowedMime[$extension])) {
        $errors[] = $label . ': niedozwolony format (dozwolone: webp, jpg, png).';
        continue;
    }

    if (isset($usedNames[strtolower($name)])) {
        $errors[] = $label . ': zduplikowana nazwa pliku.';
        continue;
    }

    if ((int) ($file['size'] ?? 0) > PWE_GALLERY_MAX_KB * 1024) {
        $errors[] = $label . ': plik przekracza limit ' . PWE_GALLERY_MAX_KB . ' KB.';
        continue;
    }

    $imageSize = @getimagesize($tmp);

    if (!$imageSize) {
        $errors[] = $label . ': plik nie jest prawidłowym obrazem.';
        continue;
    }

    $width = (int) $imageSize[0];
    $height = (int) $imageSize[1];

    if (
        max($width, $height) > PWE_GALLERY_MAX_SIDE ||
        min($width, $height) < PWE_GALLERY_MIN_SIDE
    ) {
        $errors[] = $label . ': nieprawidłowy rozmiar ' . $width . '×' . $height .
            ' (dłuższy bok maks. ' . PWE_GALLERY_MAX_SIDE .
            ' px, krótszy min. ' . PWE_GALLERY_MIN_SIDE . ' px).';
        continue;
    }

    if (class_exists('finfo')) {
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp);

        if ($mime !== '' && !in_array($mime, $allowedMime[$extension], true)) {
            $errors[] = $label . ': nieprawidłowy MIME ' . $mime . '.';
            continue;
        }
    }

    $usedNames[strtolower($name)] = true;

    $prepared[] = [
        'name' => $name,
        'tmp' => $tmp,
        'width' => $width,
        'height' => $height,
    ];
}

/*
 * Wersje optimized (600x400) przychodzą z CAP w polu optimized[], w tej samej
 * kolejności co files[]. Serwer ich nie generuje, tylko waliduje.
 */
$optFiles = !empty($_FILES['optimized'])
    ? pwe_gallery_normalize_files($_FILES['optimized'])
    : [];

if (count($optFiles) !== count($files)) {
    pwe_gallery_response([
        'status' => 'error',
        'message' => 'Liczba wersji optimized (' . count($optFiles) .
            ') nie zgadza się z liczbą zdjęć (' . count($files) . ').',
    ], 422);
}

$optTmp = [];

foreach ($optFiles as $index => $file) {
    $label = 'optimized #' . ($index + 1) . ' (' . (string) ($files[$index]['name'] ?? '') . ')';
    $tmp = (string) ($file['tmp_name'] ?? '');

    if (
        !isset($file['error']) ||
        (int) $file['error'] !== UPLOAD_ERR_OK ||
        $tmp === '' ||
        !is_uploaded_file($tmp)
    ) {
        $errors[] = $label . ': błąd uploadu.';
        continue;
    }

    if ((int) ($file['size'] ?? 0) > PWE_GALLERY_OPT_MAX_KB * 1024) {
        $errors[] = $label . ': plik przekracza limit ' . PWE_GALLERY_OPT_MAX_KB . ' KB.';
        continue;
    }

    $imageSize = @getimagesize($tmp);

    if (
        !$imageSize ||
        (int) $imageSize[0] !== PWE_GALLERY_OPT_WIDTH ||
        (int) $imageSize[1] !== PWE_GALLERY_OPT_HEIGHT
    ) {
        $errors[] = $label . ': wymagany rozmiar ' .
            PWE_GALLERY_OPT_WIDTH . '×' . PWE_GALLERY_OPT_HEIGHT .
            ($imageSize ? ', otrzymano ' . (int) $imageSize[0] . '×' . (int) $imageSize[1] : '') . '.';
        continue;
    }

    if (class_exists('finfo')) {
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp);

        if ($mime !== '' && $mime !== 'image/webp') {
            $errors[] = $label . ': wymagany format WebP, otrzymano ' . $mime . '.';
            continue;
        }
    }

    $optTmp[$index] = $tmp;
}

/* Wszystko albo nic. */
if ($errors || !$prepared) {
    pwe_gallery_response([
        'status' => 'error',
        'message' => 'Nie zapisano galerii. Popraw błędy i spróbuj ponownie.',
        'errors' => $errors,
    ], 422);
}

/*
 * Nazwy docelowe zawierają datę i godzinę podmiany, np.
 * galeria-20261216-143055-01.webp. Nowy URL przy każdej podmianie omija cache
 * przeglądarki i CDN, a wspólny prefiks zachowuje kolejność w glob().
 * Numer wynika z kolejności wysyłki, a nie z nazw nadanych przez klienta.
 */
$stamp = function_exists('wp_date') ? wp_date('Ymd-His') : gmdate('Ymd-His');

foreach ($prepared as $position => $item) {
    /* Bez błędów kolejność $prepared odpowiada kolejności files[] i optimized[]. */
    $prepared[$position]['opt_tmp'] = $optTmp[$position];
    $prepared[$position]['name'] = sprintf(
        'galeria-%s-%02d.%s',
        $stamp,
        $position + 1,
        strtolower((string) pathinfo($item['name'], PATHINFO_EXTENSION))
    );
}

/* ========================================================= */
/* DODANIE ZDJĘĆ + LIMIT                                     */
/* ========================================================= */

if (!is_dir($galleryDir) && !@mkdir($galleryDir, 0755, true) && !is_dir($galleryDir)) {
    pwe_gallery_response([
        'status' => 'error',
        'message' => 'Nie udało się utworzyć katalogu galerii.',
    ], 500);
}

/* Blokada: dwa równoległe zapisy nie mogą się przeplatać. */
$lock = @fopen($galleryDir . DIRECTORY_SEPARATOR . '.pwe-gallery.lock', 'c');

if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    pwe_gallery_response([
        'status' => 'error',
        'message' => 'Trwa inny zapis galerii. Spróbuj za chwilę.',
    ], 409);
}

$optimizedDir = $galleryDir . DIRECTORY_SEPARATOR . 'optimized';
$optimizedExtensions = ['jpeg', 'jpg', 'png', 'webp'];

$token = bin2hex(random_bytes(6));
$stageDir = $galleryDir . DIRECTORY_SEPARATOR . '.pwe-stage-' . $token;
$stageOpt = $stageDir . DIRECTORY_SEPARATOR . 'opt';
$backupDir = $galleryDir . DIRECTORY_SEPARATOR . '.pwe-old-' . $token;
$backupGal = $backupDir . DIRECTORY_SEPARATOR . 'gal';
$backupOpt = $backupDir . DIRECTORY_SEPARATOR . 'opt';

/* Stan potrzebny do wycofania zmian przy błędzie. */
$state = [
    'placed' => [],
    'moved' => [],
    'created_dirs' => [],
    'stage' => $stageDir,
    'backup' => [$backupGal, $backupOpt, $backupDir],
];

/* 1. Staging - nic produkcyjnego nie jest jeszcze ruszone. */
foreach ([$stageDir, $stageOpt, $backupDir, $backupGal, $backupOpt] as $dir) {
    if (!@mkdir($dir, 0755)) {
        pwe_gallery_fail($state, 'Nie udało się przygotować katalogów roboczych.');
    }
}

foreach ($prepared as $item) {
    $stagePath = $stageDir . DIRECTORY_SEPARATOR . $item['name'];

    if (!move_uploaded_file($item['tmp'], $stagePath)) {
        pwe_gallery_fail($state, 'Nie udało się zapisać pliku: ' . $item['name']);
    }

    @chmod($stagePath, 0644);

    /* Wersja optimized (600x400) przysłana przez CAP - też najpierw do stagingu. */
    $optPath = $stageOpt . DIRECTORY_SEPARATOR . $item['name'];

    if (!move_uploaded_file($item['opt_tmp'], $optPath)) {
        pwe_gallery_fail($state, 'Nie udało się zapisać wersji optimized: ' . $item['name']);
    }

    @chmod($optPath, 0644);
}

/* 2. Limit: najstarsze zdjęcia wypadają, aby razem było maks. PWE_GALLERY_MAX_TOTAL. */
$existing = pwe_gallery_root_images($galleryDir, $readableExtensions);

usort($existing, static function (string $a, string $b): int {
    $byTime = ((int) @filemtime($a)) <=> ((int) @filemtime($b));

    return $byTime !== 0 ? $byTime : strnatcasecmp(basename($a), basename($b));
});

$overflow = max(0, count($existing) + count($prepared) - PWE_GALLERY_MAX_TOTAL);
$toRemove = array_slice($existing, 0, $overflow);

foreach ($toRemove as $oldPath) {
    $backupPath = $backupGal . DIRECTORY_SEPARATOR . basename($oldPath);

    if (!@rename($oldPath, $backupPath)) {
        pwe_gallery_fail($state, 'Nie udało się usunąć najstarszych zdjęć.');
    }

    $state['moved'][] = ['from' => $backupPath, 'to' => $oldPath];
}

/* 3. Nowe zdjęcia dochodzą do galerii. */
foreach ($prepared as $item) {
    $stagePath = $stageDir . DIRECTORY_SEPARATOR . $item['name'];
    $targetPath = $galleryDir . DIRECTORY_SEPARATOR . $item['name'];

    if (!@rename($stagePath, $targetPath)) {
        pwe_gallery_fail($state, 'Nie udało się zapisać galerii. Przywrócono poprzedni stan.');
    }

    $state['placed'][] = $targetPath;
}

/* 4. Folder optimized: obecne pliki zastępują wersje najnowszej partii. */
if (!is_dir($optimizedDir)) {
    if (!@mkdir($optimizedDir, 0755)) {
        pwe_gallery_fail($state, 'Nie udało się utworzyć katalogu optimized.');
    }

    $state['created_dirs'][] = $optimizedDir;
}

foreach (pwe_gallery_root_images($optimizedDir, $optimizedExtensions) as $oldPath) {
    $backupPath = $backupOpt . DIRECTORY_SEPARATOR . basename($oldPath);

    if (!@rename($oldPath, $backupPath)) {
        pwe_gallery_fail($state, 'Nie udało się wyczyścić katalogu optimized. Przywrócono poprzedni stan.');
    }

    $state['moved'][] = ['from' => $backupPath, 'to' => $oldPath];
}

foreach ($prepared as $item) {
    $stagePath = $stageOpt . DIRECTORY_SEPARATOR . $item['name'];
    $targetPath = $optimizedDir . DIRECTORY_SEPARATOR . $item['name'];

    if (!@rename($stagePath, $targetPath)) {
        pwe_gallery_fail($state, 'Nie udało się zapisać katalogu optimized. Przywrócono poprzedni stan.');
    }

    $state['placed'][] = $targetPath;
}

/* 5. Sukces - sprzątanie. */
pwe_gallery_rmtree($stageDir);
pwe_gallery_rmtree($backupDir);

flock($lock, LOCK_UN);
fclose($lock);

$removed = count($toRemove);
$saved = count($prepared);
$files = pwe_gallery_list($galleryDir, $galleryUrlPath, $readableExtensions);

/* Cache stron (WP Rocket) wskazywałby na usunięte nazwy plików. */
if (function_exists('rocket_clean_domain')) {
    rocket_clean_domain();
}

pwe_gallery_send_notification(
    $notificationEmails,
    $saved,
    $removed,
    count($files),
    (string) ($_POST['changed_by_name'] ?? ''),
    (string) ($_POST['changed_by_email'] ?? '')
);

pwe_gallery_response([
    'status' => 'success',
    'message' => 'Zdjęcia zostały dodane do galerii.',
    'uploaded' => $saved,
    'removed' => $removed,
    'optimized' => $saved,
    'total' => count($files),
    'files' => $files,
    'checked_at' => gmdate('c'),
]);


/* ========================================================= */
/* FUNCTIONS                                                 */
/* ========================================================= */

function pwe_gallery_root_images(string $dir, array $extensions): array
{
    $result = [];
    $items = @scandir($dir);

    if ($items === false) {
        return $result;
    }

    foreach ($items as $entry) {
        /* Pliki ukryte (np. .pwe-*) nigdy nie są zdjęciami galerii. */
        if ($entry === '' || $entry[0] === '.') {
            continue;
        }

        $path = $dir . DIRECTORY_SEPARATOR . $entry;

        if (!is_file($path)) {
            continue;
        }

        $extension = strtolower((string) pathinfo($entry, PATHINFO_EXTENSION));

        if (in_array($extension, $extensions, true)) {
            $result[] = $path;
        }
    }

    sort($result, SORT_NATURAL | SORT_FLAG_CASE);

    return $result;
}

function pwe_gallery_list(string $dir, string $urlPath, array $extensions): array
{
    $list = [];

    foreach (pwe_gallery_root_images($dir, $extensions) as $path) {
        $size = @getimagesize($path);

        $list[] = [
            'name' => basename($path),
            'url' => $urlPath . '/' . rawurlencode(basename($path)),
            'width' => $size ? (int) $size[0] : null,
            'height' => $size ? (int) $size[1] : null,
            'size_kb' => round(((int) @filesize($path)) / 1024, 1),
            'modified' => gmdate('c', (int) @filemtime($path)),
        ];
    }

    return $list;
}

function pwe_gallery_safe_name(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = strtolower(trim($name));
    $name = preg_replace('/\s+/', '-', $name) ?? '';
    $name = preg_replace('/[^a-z0-9._-]/', '', $name) ?? '';
    $name = preg_replace('/\.{2,}/', '.', $name) ?? '';
    $name = ltrim($name, '.-_');

    return strlen($name) > 100 ? '' : $name;
}

function pwe_gallery_restore(array $moved): void
{
    foreach (array_reverse($moved) as $item) {
        if (is_file($item['from'])) {
            @rename($item['from'], $item['to']);
        }
    }
}

function pwe_gallery_rmtree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    foreach ((array) @scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = $dir . DIRECTORY_SEPARATOR . $entry;

        if (is_dir($path) && !is_link($path)) {
            pwe_gallery_rmtree($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}

/* Wycofanie zmian: nowe pliki znikają, stare wracają na miejsce. */
function pwe_gallery_fail(array $state, string $message): void
{
    foreach ($state['placed'] as $path) {
        @unlink($path);
    }

    pwe_gallery_restore($state['moved']);

    foreach ($state['created_dirs'] as $dir) {
        @rmdir($dir);
    }

    pwe_gallery_rmtree($state['stage']);

    /* Backup kasujemy tylko, jeśli jest pusty (po udanym restore). */
    foreach ($state['backup'] as $dir) {
        @rmdir($dir);
    }

    pwe_gallery_response([
        'status' => 'error',
        'message' => $message,
    ], 500);
}

function pwe_gallery_send_notification(
    array $recipients,
    int $saved,
    int $removed,
    int $total,
    string $changedByName = '',
    string $changedByEmail = ''
): void {
    if (!function_exists('wp_mail') || !function_exists('sanitize_email')) {
        return;
    }

    $recipients = array_values(array_filter(array_map('sanitize_email', $recipients)));

    if (!$recipients) {
        return;
    }

    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $siteUrl = function_exists('home_url')
        ? home_url('/')
        : (($host !== '') ? 'https://' . $host . '/' : '');

    $capUrl = 'https://cap.warsawexpo.eu/fairs/info/' . $host;

    $actor = trim($changedByName);

    if ($changedByEmail !== '') {
        $actor .= ($actor !== '' ? ' <' : '') .
            $changedByEmail .
            ($actor !== '' ? '>' : '');
    }

    if ($actor === '') {
        $actor = 'CAP';
    }

    $lines = [
        'Dodano zdjęcia do galerii przez panel CAP.',
        '',
        'Strona WordPress: ' . ($siteUrl !== '' ? $siteUrl : $host),
        'Strona w CAP: ' . $capUrl,
        'Wykonał: ' . $actor,
        'Data: ' . (function_exists('wp_date') ? wp_date('Y-m-d H:i:s') : gmdate('Y-m-d H:i:s')),
        '',
        'Dodano zdjęć: ' . $saved,
        'Usunięto najstarszych: ' . $removed,
        'W galerii razem: ' . $total,
        'Folder optimized zastąpiony wersjami 600x400 nowych zdjęć: ' . $saved,
    ];

    wp_mail(
        $recipients,
        '[PWE CAP] Zaktualizowano galerię - ' . ($host !== '' ? $host : 'WordPress'),
        implode("\n", $lines),
        ['Content-Type: text/plain; charset=UTF-8']
    );
}

function pwe_gallery_normalize_files(array $files): array
{
    if (!isset($files['name'])) {
        return [];
    }

    if (!is_array($files['name'])) {
        return [$files];
    }

    $normalized = [];
    $count = count($files['name']);

    for ($i = 0; $i < $count; $i++) {
        $normalized[] = [
            'name' => $files['name'][$i] ?? '',
            'type' => $files['type'][$i] ?? '',
            'tmp_name' => $files['tmp_name'][$i] ?? '',
            'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size' => $files['size'][$i] ?? 0,
        ];
    }

    return $normalized;
}

function pwe_gallery_response(array $data, int $code = 200): void
{
    http_response_code($code);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    exit;
}
