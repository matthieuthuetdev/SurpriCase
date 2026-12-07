<?php

namespace App\Service;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\HttpFoundation\Request;

final class ErrorReporter
{
    public function __construct(private Mailer $mailer, private Database $database, private string $projectDir)
    {
    }

    public function report(\Throwable $exception, Request $request, int $statusCode = 500): void
    {
        $request->attributes->set('_surpricase_error_reported', true);
        try {
            $account = $this->resolveAccount($request);
            if (!$this->claimNotification($exception, $request, $account['id'] ?? null)) return;

            $route = (string) $request->attributes->get('_route', 'route inconnue');
            $path = preg_replace('~(?<=/)[a-f0-9]{32,64}(?=/|$)~i', '[jeton masqué]', $request->getPathInfo()) ?? '/';
            $queryKeys = array_map('strval', array_keys($request->query->all()));
            sort($queryKeys);
            $userId = $account['id'] ?? ($request->hasSession() ? $request->getSession()->get('user_id') : null);

            $details = [
                'SurpriCase a rencontré une erreur côté serveur.',
                'Date : '.(new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format('Y-m-d H:i:s T'),
                'HTTP : '.$statusCode,
                'Méthode : '.$request->getMethod(),
                'Route : '.$route,
                'Chemin : '.$path,
                'Paramètres de requête (noms uniquement) : '.($queryKeys === [] ? 'aucun' : implode(', ', $queryKeys)),
                'Compte connecté (ID) : '.($userId === null ? 'aucun' : (string) $userId),
                'Compte concerné : '.($account ? trim($account['first_name'].' '.$account['last_name']).' (ID '.$account['id'].')' : 'non identifié'),
                'Adresse e-mail du compte : '.($account['email'] ?? 'non disponible'),
                'Navigateur : '.($request->headers->get('User-Agent') ?: 'inconnu'),
                '',
                'Exception :',
                $this->exceptionDetails($exception),
                '',
                'Le rapport exclut les mots de passe, cookies, en-têtes d’authentification, formulaires et valeurs des paramètres URL.',
            ];
            $body = $this->clean(implode("\n", $details));
            $recipient = $this->setting('ERROR_REPORT_EMAIL')
                ?: $this->setting('NEWSLETTER_ADMIN_EMAIL')
                ?: 'mthuet.pro@gmail.com';
            $subject = sprintf('[SurpriCase] Erreur serveur HTTP %d — %s', $statusCode, $route);
            $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><body style="font-family:Arial,sans-serif;color:#30282a">'
                .'<h1 style="color:#9e3447">Erreur serveur SurpriCase (HTTP '.(int) $statusCode.')</h1>'
                .'<pre style="white-space:pre-wrap;overflow-wrap:anywhere;background:#f7f2ef;padding:18px;border-radius:8px">'
                .htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                .'</pre></body></html>';
            $this->mailer->send($recipient, $subject, $body, $html);
        } catch (\Throwable $reportingFailure) {
            error_log('SurpriCase error notification failed: '.$this->clean($reportingFailure->getMessage()));
        }
    }

    private function resolveAccount(Request $request): ?array
    {
        try {
            $pdo = $this->database->pdo();
            $userId = (int) $request->attributes->get('_surpricase_verified_error_user_id', 0);
            if ($userId <= 0) $userId = $request->hasSession() ? (int) $request->getSession()->get('user_id', 0) : 0;
            if ($userId > 0) {
                $statement = $pdo->prepare('SELECT id, first_name, last_name, email FROM users WHERE id = ? LIMIT 1');
                $statement->execute([$userId]);
                $account = $statement->fetch();
                if ($account) return $account;
            }

            return null;
        } catch (\Throwable $lookupFailure) {
            error_log('Unable to resolve the account for a SurpriCase error report: '.$this->clean($lookupFailure->getMessage()));
        }

        return null;
    }

    private function claimNotification(\Throwable $exception, Request $request, ?int $userId): bool
    {
        $directory = $this->projectDir.'/var/error-report-locks';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            error_log('SurpriCase error notification throttle directory is unavailable.');
            return true;
        }

        $route = (string) $request->attributes->get('_route', '');
        $fingerprint = hash('sha256', $exception::class.'|'.$exception->getFile().'|'.$exception->getLine().'|'.$route.'|'.($userId ?? 'no-account'));
        $handle = @fopen($directory.'/'.$fingerprint.'.lock', 'c+');
        if ($handle === false) {
            error_log('SurpriCase error notification throttle lock is unavailable.');
            return true;
        }

        try {
            if (!flock($handle, LOCK_EX)) return true;
            $lastSentAt = (int) stream_get_contents($handle);
            if ($lastSentAt > time() - 600) return false;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) time());
            fflush($handle);
            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function exceptionDetails(\Throwable $exception): string
    {
        $parts = [];
        for ($depth = 0; $exception !== null && $depth < 5; $depth++, $exception = $exception->getPrevious()) {
            $parts[] = sprintf(
                "%s: %s\nEmplacement : %s:%d\nTrace :\n%s",
                $exception::class,
                $exception->getMessage(),
                $exception->getFile(),
                $exception->getLine(),
                $exception->getTraceAsString(),
            );
        }

        return implode("\n\nCause précédente :\n", $parts);
    }

    private function clean(string $value): string
    {
        $value = preg_replace('/\b(?:sk_(?:test|live)_[A-Za-z0-9]+|whsec_[A-Za-z0-9]+)\b/', '[secret masqué]', $value) ?? $value;
        $value = preg_replace('/(?i)\b(password|passwd|secret|authorization|api[_-]?key|token)(\s*[:=]\s*)[^\s,;]+/', '$1$2[masqué]', $value) ?? $value;
        return mb_substr($value, 0, 30000, 'UTF-8');
    }

    private function setting(string $name): string
    {
        return trim((string) ($_SERVER[$name] ?? $_ENV[$name] ?? getenv($name) ?: ''));
    }
}
