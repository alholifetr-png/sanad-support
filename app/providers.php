<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : providers.php
 *  Description : مزودو نماذج الذكاء الاصطناعي ومحرك المتجهات (Embeddings)
 *  Version     : 3.0.7
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

const PROVIDERS = [
    'google'     => ['Google AI (Gemini)', 'https://generativelanguage.googleapis.com/v1beta/openai'],
    'groq'       => ['Groq', 'https://api.groq.com/openai/v1'],
    'openai'     => ['OpenAI', 'https://api.openai.com/v1'],
    'openrouter' => ['OpenRouter (متعدد المزودين)', 'https://openrouter.ai/api/v1'],
    'mistral'    => ['Mistral AI', 'https://api.mistral.ai/v1'],
    'deepseek'   => ['DeepSeek', 'https://api.deepseek.com/v1'],
    'anthropic'  => ['Anthropic Claude', 'https://api.anthropic.com/v1'],
];

const EMBED_MODELS = [
    ''                                         => 'محلي ذكي (BM25 + جذور عربية + N-gram) — بدون API',
    'openai:text-embedding-3-small'            => 'OpenAI — text-embedding-3-small (موصى به)',
    'google:gemini-embedding-001'              => 'Google Gemini — gemini-embedding-001',
    'google:gemini-embedding-2'                => 'Google Gemini — gemini-embedding-2',
    'openrouter:openai/text-embedding-3-small' => 'OpenRouter — text-embedding-3-small',
    'mistral:mistral-embed'                    => 'Mistral — mistral-embed',
];

function ai_key(string $p): string
{
    $v = setting("key_$p");
    if ($v !== '') return decrypt($v);
    return $p === 'anthropic' ? (string)config('ai')['api_key'] : '';
}

function ai_enabled(): array
{
    return json_decode(setting('ai_models') ?: '[]', true) ?: [];
}

function ai_choice(?string $wanted): string
{
    $on = ai_enabled();
    if ($wanted && in_array($wanted, $on, true)) return $wanted;
    $def = setting('ai_default');
    return in_array($def, $on, true) ? $def : ($on[0] ?? 'anthropic:' . config('ai')['model']);
}

function ai_limits(): array
{
    $cfg   = config('ai');
    $daily = setting('ai_daily_limit');
    $user  = setting('ai_user_limit');
    $staff = setting('ai_staff_limit');
    return [
        'daily' => $daily !== '' ? max(10, (int)$daily) : (int)$cfg['daily_calls_limit'],
        'user'  => $user !== '' ? max(1, (int)$user) : (int)$cfg['per_user_daily_limit'],
        'staff' => $staff !== '' ? max(0, (int)$staff) : 500, // 0 = بلا حد خاص بالموظف (يخضع للسقف العام فقط)
    ];
}

function ai_embed_model(): string
{
    $m = setting('ai_embed_model');
    if ($m !== '' && isset(EMBED_MODELS[$m])) {
        [$p] = explode(':', $m, 2);
        if (ai_key($p) !== '') return $m;
    }
    return '';
}

function ai_http(string $p, string $url, ?array $payload = null): array
{
    $key = ai_key($p);
    if ($key === '') return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'API key missing'];

    $h = ['content-type: application/json'];
    array_push(
        $h,
        ...($p === 'anthropic'
            ? ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01']
            : ['authorization: Bearer ' . $key])
    );
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => $h,
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    $d    = is_string($res) ? json_decode($res) : null;

    if ($code === 200 && is_object($d)) {
        return ['ok' => true, 'code' => $code, 'data' => $d, 'error' => ''];
    }
    $apiErr = is_object($d) ? ($d->error->message ?? $d->message ?? '') : '';
    return ['ok' => false, 'code' => $code, 'data' => $d, 'error' => $apiErr ?: ($err ?: "HTTP $code")];
}

/** توليد متجه دلالي (Embedding Vector) للنصوص */
function ai_embed(string $text, ?string $embedModel = null, ?string &$error = null): ?array
{
    $chosen = $embedModel ?? ai_embed_model();
    if ($chosen === '' || !str_contains($chosen, ':')) {
        $error = 'لم يتم تحديد نموذج Embeddings.';
        return null;
    }
    [$p, $model] = explode(':', $chosen, 2);
    if (!isset(PROVIDERS[$p]) || $p === 'anthropic' || ai_key($p) === '') {
        $error = 'مفتاح API غير مضبوط للمزود: ' . $p;
        return null;
    }

    $clean = mb_substr(trim($text), 0, 6000);
    if ($clean === '') {
        $error = 'النص فارغ.';
        return null;
    }

    $r = ai_http($p, PROVIDERS[$p][1] . '/embeddings', [
        'model' => $model,
        'input' => $clean,
    ]);
    if (!$r['ok']) {
        $error = (string)$r['error'];
        return null;
    }

    $vec = $r['data']->data[0]->embedding ?? null;
    if (!is_array($vec) || count($vec) < 8) {
        $error = 'استجابة المتجهات غير صالحة من المزود.';
        return null;
    }
    return array_map('floatval', $vec);
}

function ai_fetch_models(string $p, ?string &$error = null): array
{
    $r = ai_http($p, PROVIDERS[$p][1] . '/models' . ($p === 'anthropic' ? '?limit=1000' : ''));
    if (!$r['ok']) {
        $error = (string)$r['error'];
        return [];
    }
    $ids = array_map(fn($m) => preg_replace('~^models/~', '', (string)$m->id), $r['data']->data ?? []);
    return array_values(preg_grep('~embed|whisper|tts|audio|image|imagen|veo|dall|moderation|guard|realtime|transcri~i', $ids, PREG_GREP_INVERT));
}

function ai_candidates(string $first): array
{
    $all = array_unique([$first, ai_choice(null), ...ai_enabled()]);
    $all = array_values(array_filter($all, fn($m) => ai_key(explode(':', $m, 2)[0]) !== ''));
    $ok = $cool = [];
    foreach ($all as $m) {
        if ((int)setting('cd_' . md5($m)) > time()) $cool[] = $m;
        else $ok[] = $m;
    }
    return [...$ok, ...$cool];
}

function ai_call(array $payload): array
{
    $start = time();
    $last  = null;
    foreach (ai_candidates($payload['model']) as $m) {
        try {
            return ai_call_one(['model' => $m] + $payload);
        } catch (RuntimeException $ex) {
            $last = $ex;
            set_setting('cd_' . md5($m), (string)(time() + 300));
            error_log("ai failover from $m: " . $ex->getMessage());
        }
        if (time() - $start > 90) break;
    }
    throw $last ?? new RuntimeException('AI: no model with an API key');
}

function ai_call_one(array $payload): array
{
    [$p, $model] = explode(':', $payload['model'], 2);
    $payload['model'] = $model;
    if ($p === 'anthropic') {
        foreach ($payload['messages'] as &$mm) {
            if (!is_array($mm['content'])) continue;
            $mm['content'] = array_map(function ($b) {
                $b = (array)$b;
                unset($b['raw'], $b['raw_from']);
                return $b;
            }, $mm['content']);
        }
        unset($mm);
        $r = ai_http($p, (string)config('ai')['endpoint'], $payload);
        if (!$r['ok'] || !isset($r['data']->content)) {
            throw new RuntimeException('AI anthropic failed: ' . $r['error']);
        }
        return (array)$r['data'];
    }

    $msgs      = [['role' => 'system', 'content' => $payload['system']]];
    $toolNames = [];
    foreach ($payload['messages'] as $m) {
        if (is_string($m['content'])) {
            $msgs[] = $m;
            continue;
        }
        if (in_array('image', array_map(fn($b) => ((array)$b)['type'] ?? '', $m['content']), true)) {
            $msgs[] = ['role' => 'user', 'content' => array_map(fn($b) => $b['type'] === 'image'
                ? ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $b['source']['media_type'] . ';base64,' . $b['source']['data']]]
                : $b, $m['content'])];
            continue;
        }
        $text  = '';
        $calls = [];
        foreach ($m['content'] as $b) {
            $b = (object)$b;
            if ($b->type === 'tool_result') {
                $toolMsg = [
                    'role'         => 'tool',
                    'tool_call_id' => (string)$b->tool_use_id,
                    'content'      => (string)$b->content,
                ];
                if (isset($toolNames[$b->tool_use_id])) {
                    $toolMsg['name'] = $toolNames[$b->tool_use_id];
                }
                $msgs[] = $toolMsg;
            } elseif ($b->type === 'tool_use') {
                $toolNames[$b->id] = $b->name;
                if (($b->raw_from ?? '') === "$p:$model" && is_object($b->raw ?? null)) {
                    $rawCall = clone $b->raw;
                    if (isset($rawCall->function) && trim((string)($rawCall->function->arguments ?? '')) === '') {
                        $rawCall->function->arguments = '{}';
                    }
                    $calls[] = $rawCall;
                } else {
                    $argsJson = json_encode($b->input ?? new stdClass(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    if ($argsJson === '[]' || $argsJson === false) $argsJson = '{}';
                    $c = ['id' => $b->id, 'type' => 'function', 'function' => ['name' => $b->name, 'arguments' => $argsJson]];
                    if ($p === 'google') $c['extra_content'] = ['google' => ['thought_signature' => 'skip_thought_signature_validator']];
                    $calls[] = $c;
                }
            } elseif ($b->type === 'text') {
                $text .= $b->text;
            }
        }
        if ($calls) {
            $msgs[] = ['role' => 'assistant', 'content' => $text !== '' ? $text : '', 'tool_calls' => $calls];
        }
    }
    $tools = array_map(
        fn($t) => ['type' => 'function', 'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['input_schema']]],
        $payload['tools']
    );
    $body = [
        'model'      => $model,
        'messages'   => $msgs,
        'max_tokens' => (int)($payload['max_tokens'] ?? 1500),
    ];
    if ($tools) $body['tools'] = $tools;

    $r = ai_http($p, PROVIDERS[$p][1] . '/chat/completions', $body);
    $m = $r['data']->choices[0]->message ?? null;
    if (!$r['ok'] || !$m) {
        throw new RuntimeException("AI $p failed: " . $r['error']);
    }

    $content = [];
    if (!empty($m->content)) $content[] = (object)['type' => 'text', 'text' => $m->content];
    foreach ($m->tool_calls ?? [] as $i => $c) {
        $cid     = !empty($c->id) ? (string)$c->id : ('call_' . bin2hex(random_bytes(6)) . '_' . $i);
        $rawArgs = (string)($c->function->arguments ?? '{}');
        $decoded = json_decode($rawArgs ?: '{}');
        if (!is_object($decoded)) $decoded = new stdClass();
        $content[] = (object)[
            'type'     => 'tool_use',
            'id'       => $cid,
            'name'     => (string)$c->function->name,
            'input'    => $decoded,
            'raw'      => $c,
            'raw_from' => "$p:$model",
        ];
    }
    return ['content' => $content, 'stop_reason' => empty($m->tool_calls) ? 'end_turn' : 'tool_use'];
}