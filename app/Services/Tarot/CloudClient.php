<?php

namespace App\Services\Tarot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

final class CloudClient
{
    /** A provider succeeds only after the scenario's own validation passes. */
    public function request(string $input, string $system, array $fields, int $tokens, callable $validate): string|array|null
    {
        $schema = [
            'type' => 'object',
            'properties' => array_fill_keys($fields, ['type' => 'string']),
            'required' => $fields,
            'additionalProperties' => false,
        ];
        foreach (array_unique(config('tarot.order')) as $name) {
            if (! in_array($name, ['cloudflare', 'groq'], true)) {
                continue;
            }
            $config = config("tarot.$name");
            $key = trim((string) $config['key']);
            $model = trim((string) $config['model']);
            $pause = "tarot:cooldown:$name";
            if (! $key || ! $model || Cache::has($pause)) {
                continue;
            }

            $cf = $name === 'cloudflare';
            if ($cf) {
                $account = trim((string) $config['account']);
                if (! preg_match('/^[a-f0-9]{32}$/iD', $account) || ! preg_match('~^@?cf/[\w.-]+/[\w.-]+$~D', $model)) {
                    continue;
                }
                $url = "https://api.cloudflare.com/client/v4/accounts/$account/ai/run/@".ltrim($model, '@');
                $body = ['response_format' => ['type' => 'json_schema', 'json_schema' => $schema]];
            } else {
                $url = 'https://api.groq.com/openai/v1/chat/completions';
                $body = ['model' => $model, 'response_format' => ['type' => 'json_object']];
                if (in_array($model, ['openai/gpt-oss-120b', 'openai/gpt-oss-20b'], true)) {
                    $body['reasoning_effort'] = 'low';
                    $body['max_tokens'] = 2048;
                    $body['response_format'] = [
                        'type' => 'json_schema',
                        'json_schema' => ['name' => 'reading', 'strict' => true, 'schema' => $schema],
                    ];
                }
            }
            $instructions = $system.' Верни только JSON по схеме: '.json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            try {
                $response = Http::withoutRedirecting()->withToken($key)->connectTimeout(3)
                    ->timeout(max(1, min(18, config('tarot.cloud_timeout'))))
                    ->post($url, $body + [
                        'messages' => [['role' => 'system', 'content' => $instructions], ['role' => 'user', 'content' => $input]],
                        'max_tokens' => max(300, min(1000, $tokens * 2)),
                        'temperature' => 0.2,
                    ]);
            } catch (ConnectionException) {
                continue;
            } catch (Throwable) {
                // Transport exceptions can include headers. Never log the exception.
                return null;
            }

            if ($response->status() === 429 || $response->serverError() || $response->status() === 408) {
                $retry = trim((string) $response->header('Retry-After'));
                $seconds = ctype_digit($retry) ? (int) $retry : (int) strtotime($retry) - now()->timestamp;
                if ($seconds > 0) {
                    Cache::put($pause, true, $seconds);
                }

                continue;
            }
            if (! $response->successful()) {
                return null;
            }
            try {
                if ($cf && $response->json('success') === false) {
                    continue;
                }
                $raw = $response->json($cf ? 'result.response' : 'choices.0.message.content');
                $parts = is_array($raw) ? $raw : json_decode($raw ?? '', true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($parts) || count($parts) !== count($fields)) {
                    continue;
                }
                foreach ($fields as $field) {
                    $value = $parts[$field] ?? null;
                    if (! is_string($value) || ! preg_match('/[а-яё]/iu', $value) || str_contains($value, $key)
                        || preg_match('/судьба.{0,60}сводит|обеспеч\w*.{0,45}будущ|(?:чувства|эмоции) партн[её]р\w* (?:направлены|скрыты)|предопределено/iu', $value)) {
                        continue 2;
                    }
                }
                $answer = $validate(json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                if ($answer !== null) {
                    return $answer;
                }
            } catch (Throwable) {
                // Invalid JSON or a failed scenario validator: try the remaining provider.
                continue;
            }
        }

        return null;
    }
}
