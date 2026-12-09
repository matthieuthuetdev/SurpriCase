<?php

namespace App\Service;

use PDO;
use Symfony\Component\HttpFoundation\Request;

final class SiteMaintenanceService
{
    private PDO $pdo;
    private string $stateFile;

    public function __construct(Database $database, private string $projectDir)
    {
        $this->pdo = $database->pdo();
        $this->stateFile = $projectDir.'/var/site-maintenance.json';
    }

    public function state(): ?array
    {
        if (!is_file($this->stateFile)) return null;
        $data = json_decode((string) @file_get_contents($this->stateFile), true);
        if (!is_array($data) || !isset($data['ends_at'], $data['reason'])) return null;
        $data['active'] = !empty($data['active']) && (int) $data['ends_at'] > time();
        $data['updates'] = is_array($data['updates'] ?? null) ? $data['updates'] : [];
        return $data;
    }

    public function write(array $state): void
    {
        $directory = dirname($this->stateFile);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new \RuntimeException('Impossible de créer le dossier de maintenance.');
        }
        $temporary = $this->stateFile.'.'.bin2hex(random_bytes(6)).'.tmp';
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (file_put_contents($temporary, $json."\n", LOCK_EX) === false || !rename($temporary, $this->stateFile)) {
            @unlink($temporary);
            throw new \RuntimeException('Impossible d’enregistrer la maintenance.');
        }
        @chmod($this->stateFile, 0640);
    }

    public function isAdministrator(Request $request): bool
    {
        if (!$request->hasSession()) return false;
        $userId = filter_var($request->getSession()->get('user_id'), FILTER_VALIDATE_INT);
        if (!$userId || $userId < 1) return false;
        $query = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
        $query->execute([$userId]);
        $email = strtolower((string) $query->fetchColumn());
        $adminEmail = strtolower(trim((string) ($_SERVER['NEWSLETTER_ADMIN_EMAIL'] ?? $_ENV['NEWSLETTER_ADMIN_EMAIL'] ?? 'mthuet.pro@gmail.com')));
        return $email !== '' && $email === $adminEmail;
    }

    public function legacyMaintenanceEnabled(): bool
    {
        if (is_file($this->projectDir.'/var/maintenance-active')) return true;
        $value = $_SERVER['MAINTENANCE'] ?? $_ENV['MAINTENANCE'] ?? getenv('MAINTENANCE');
        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    public function isRecipientCalendarPath(string $path): bool
    {
        return preg_match('~^/cadeau/[a-f0-9]{48}$~', $path) === 1;
    }
}
