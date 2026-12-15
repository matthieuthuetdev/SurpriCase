<?php

namespace App\Service;

final class OpenAiService
{
    public function text(string $instructions, string $input): array
    {
        $model = $this->setting('OPENAI_TEXT_MODEL', 'gpt-6-luna');
        $result = $this->request('https://api.openai.com/v1/responses', [
            'model' => $model,
            'instructions' => $instructions,
            'input' => $input,
            'max_output_tokens' => 1200,
        ]);
        $output = '';
        foreach (($result['output'] ?? []) as $item) {
            foreach (($item['content'] ?? []) as $content) {
                if (($content['type'] ?? '') === 'output_text') $output .= (string) ($content['text'] ?? '');
            }
        }
        if ($output === '') throw new \RuntimeException('La réponse de l’IA ne contient pas de texte.');
        return ['text' => trim($output), 'model' => (string) ($result['model'] ?? $model), 'usage' => $result['usage'] ?? [], 'request_id' => $result['id'] ?? null];
    }

    public function image(string $prompt): array
    {
        $model = $this->setting('OPENAI_IMAGE_MODEL', 'gpt-image-2.6-flare');
        $result = $this->request('https://api.openai.com/v1/images/generations', [
            'model' => $model,
            'prompt' => $prompt,
            'size' => '1024x1024',
            'quality' => 'low',
            'n' => 1,
            'output_format' => 'png',
        ]);
        $encoded = $result['data'][0]['b64_json'] ?? null;
        if (!is_string($encoded) || $encoded === '') throw new \RuntimeException('L’API n’a pas renvoyé l’image.');
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || strlen($bytes) > 12 * 1024 * 1024) throw new \RuntimeException('Le fichier image reçu est invalide ou trop volumineux.');
        return ['bytes' => $bytes, 'model' => (string) ($result['model'] ?? $model), 'usage' => $result['usage'] ?? [], 'request_id' => $result['id'] ?? null];
    }

    public function summarizeAdminSupport(array $events): string
    {
        $safeEvents = array_map(static fn (array $event): array => [
            'heure' => (string) ($event['created_at'] ?? ''),
            'type' => (string) ($event['event_type'] ?? ''),
            'page_ou_action' => (string) ($event['page_label'] ?? ''),
            'methode' => (string) ($event['http_method'] ?? ''),
            'resultat_http' => (int) ($event['response_status'] ?? 0),
        ], $events);
        $result = $this->text(
            'Rédige un bref résumé factuel en français d’une session de support SurpriCase à partir de la liste de pages consultées et d’actions. N’invente rien, ne déduis aucun contenu de champ, ne donne aucun conseil. Mentionne les pages et actions principales dans l’ordre et les éventuelles réponses HTTP en erreur. 5 phrases maximum.',
            json_encode($safeEvents, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
        return mb_substr($result['text'], 0, 4000);
    }

    private function request(string $url, array $payload): array
    {
        $key = $this->setting('OPENAI_API_KEY', '');
        if ($key === '') throw new \RuntimeException('La clé OPENAI_API_KEY n’est pas configurée sur le serveur.');
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$key, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);
        if (!is_string($body)) throw new \RuntimeException('Impossible de joindre OpenAI : '.$curlError);
        $decoded = json_decode($body, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            $message = is_array($decoded) ? (string) ($decoded['error']['message'] ?? 'Erreur API') : 'Réponse illisible';
            throw new \RuntimeException('OpenAI (HTTP '.$status.') : '.mb_substr($message, 0, 350));
        }
        return $decoded;
    }

    private function setting(string $name, string $fallback): string
    {
        return trim((string) ($_SERVER[$name] ?? $_ENV[$name] ?? getenv($name) ?: $fallback));
    }
}
