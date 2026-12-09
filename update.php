<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}

$repositoryDir = __DIR__;
$appDir = $repositoryDir.DIRECTORY_SEPARATOR.'SurpriCase';
$environmentFile = $appDir.DIRECTORY_SEPARATOR.'.env.local';
$maintenanceFile = $appDir.DIRECTORY_SEPARATOR.'var'.DIRECTORY_SEPARATOR.'maintenance-active';
$tokenFile = $appDir.DIRECTORY_SEPARATOR.'var'.DIRECTORY_SEPARATOR.'maintenance-health-token';
$lockPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'surpricase-update.lock';
$healthUrl = $argv[1] ?? 'https://surpricase.fr/';
$branch = $argv[2] ?? 'main';

function runCommand(array $command, string $workingDirectory): void
{
    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $workingDirectory);
    if (!is_resource($process)) {
        throw new RuntimeException('Impossible de démarrer la commande : '.implode(' ', $command));
    }

    $code = proc_close($process);
    if ($code !== 0) {
        throw new RuntimeException('La commande a échoué (code '.$code.') : '.implode(' ', $command));
    }
}

function setMaintenanceValue(string $file, bool $enabled): void
{
    $directory = dirname($file);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Impossible de créer le dossier de configuration privé.');
    }

    $contents = is_file($file) ? (string) file_get_contents($file) : '';
    $newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
    $lines = preg_split('/\r\n|\n|\r/', $contents) ?: [];
    $replacement = 'MAINTENANCE='.($enabled ? '1' : '0');
    $found = false;
    foreach ($lines as &$line) {
        if (preg_match('/^\s*MAINTENANCE\s*=/', $line)) {
            $line = $replacement;
            $found = true;
        }
    }
    unset($line);
    if (!$found) {
        $lines[] = $replacement;
    }

    $temporary = $file.'.'.bin2hex(random_bytes(5)).'.tmp';
    if (file_put_contents($temporary, implode($newline, $lines).$newline, LOCK_EX) === false) {
        throw new RuntimeException('Impossible d’écrire le réglage de maintenance.');
    }
    @chmod($temporary, 0600);
    if (!rename($temporary, $file)) {
        @unlink($temporary);
        throw new RuntimeException('Impossible de remplacer le fichier .env.local.');
    }
    @chmod($file, 0600);
}

function checkHomepage(string $url, string $token): void
{
    if (!filter_var($url, FILTER_VALIDATE_URL) || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
        throw new RuntimeException('L’URL de vérification doit être une URL HTTPS valide.');
    }

    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['X-SurpriCase-Maintenance-Check: '.$token, 'Cache-Control: no-cache'],
        CURLOPT_USERAGENT => 'SurpriCase-update-health-check/1.0',
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);

    if ($body === false) {
        throw new RuntimeException('Vérification HTTP impossible : '.$error);
    }
    if ($status !== 200 || !is_string($body) || trim($body) === '') {
        throw new RuntimeException('La page d’accueil n’a pas répondu correctement (HTTP '.$status.').');
    }
}

$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Une mise à jour SurpriCase est déjà en cours.\n");
    exit(1);
}

$maintenanceEnabled = false;
try {
    if (!is_dir($appDir) || !is_dir($repositoryDir.'/.git')) {
        throw new RuntimeException('Le dépôt Git ou le dossier Symfony est introuvable.');
    }
    if (!preg_match('/^[A-Za-z0-9._\/-]+$/', $branch)) {
        throw new RuntimeException('Nom de branche invalide.');
    }

    fwrite(STDOUT, "Activation de la maintenance…\n");
    setMaintenanceValue($environmentFile, true);
    $maintenanceEnabled = true;
    if (!is_dir(dirname($maintenanceFile)) && !mkdir(dirname($maintenanceFile), 0750, true) && !is_dir(dirname($maintenanceFile))) {
        throw new RuntimeException('Impossible d’activer le marqueur de maintenance.');
    }
    if (file_put_contents($maintenanceFile, (string) time(), LOCK_EX) === false) {
        throw new RuntimeException('Impossible d’activer le marqueur de maintenance.');
    }
    @chmod($maintenanceFile, 0600);
    sleep(2);

    fwrite(STDOUT, "Récupération des mises à jour Git…\n");
    runCommand(['git', 'pull', '--ff-only', 'origin', $branch], $repositoryDir);
    sleep(2);

    fwrite(STDOUT, "Installation des dépendances verrouillées…\n");
    runCommand(['composer', 'install', '--no-dev', '--prefer-dist', '--no-interaction', '--optimize-autoloader'], $appDir);

    fwrite(STDOUT, "Mise à jour du schéma de base et vidage du cache…\n");
    runCommand([PHP_BINARY, 'bin/console', 'app:database:migrate', '--env=prod', '--no-interaction'], $appDir);
    runCommand([PHP_BINARY, 'bin/console', 'cache:clear', '--env=prod', '--no-interaction'], $appDir);

    if (!is_dir(dirname($tokenFile)) && !mkdir(dirname($tokenFile), 0750, true) && !is_dir(dirname($tokenFile))) {
        throw new RuntimeException('Impossible de préparer la vérification de santé.');
    }
    $healthToken = bin2hex(random_bytes(32));
    if (file_put_contents($tokenFile, $healthToken, LOCK_EX) === false) {
        throw new RuntimeException('Impossible de préparer le jeton de vérification.');
    }
    @chmod($tokenFile, 0600);

    fwrite(STDOUT, "Vérification de la page d’accueil en ligne…\n");
    checkHomepage($healthUrl, $healthToken);

    setMaintenanceValue($environmentFile, false);
    if (is_file($maintenanceFile) && !unlink($maintenanceFile)) {
        setMaintenanceValue($environmentFile, true);
        throw new RuntimeException('Le site a été vérifié, mais le mode maintenance n’a pas pu être désactivé.');
    }
    $maintenanceEnabled = false;
    @unlink($tokenFile);
    fwrite(STDOUT, "Mise à jour terminée. Le site répond correctement et la maintenance est désactivée.\n");
} catch (Throwable $exception) {
    @unlink($tokenFile);
    fwrite(STDERR, "Échec de la mise à jour : ".$exception->getMessage()."\n");
    if ($maintenanceEnabled) {
        fwrite(STDERR, "Le site reste en maintenance pour éviter d’exposer une version incomplète. Corrigez l’erreur, puis relancez update.php.\n");
    }
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
