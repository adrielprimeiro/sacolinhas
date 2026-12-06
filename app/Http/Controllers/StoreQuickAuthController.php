<?php

namespace App\Http\Controllers;

use App\Http\Middleware\TrackLastVisitedUrl;
use App\Models\User;
use App\Services\Whatsapp\EvolutionApiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class StoreQuickAuthController extends Controller
{
    /**
     * DDDs brasileiros oficiais (ANATEL).
     */
    private const VALID_BRAZIL_DDDS = [
        '11', '12', '13', '14', '15', '16', '17', '18', '19',
        '21', '22', '24', '27', '28',
        '31', '32', '33', '34', '35', '37', '38',
        '41', '42', '43', '44', '45', '46', '47', '48', '49',
        '51', '53', '54', '55',
        '61', '62', '63', '64', '65', '66', '67', '68', '69',
        '71', '73', '74', '75', '77', '79',
        '81', '82', '83', '84', '85', '86', '87', '88', '89',
        '91', '92', '93', '94', '95', '96', '97', '98', '99',
    ];

    /**
     * Domínios de e-mail descartáveis / usados por bots de spam.
     */
    private const DISPOSABLE_EMAIL_DOMAINS = [
        'merepost.com',
        'mailinator.com',
        'guerrillamail.com',
        'guerrillamail.net',
        'guerrillamail.org',
        'sharklasers.com',
        'grr.la',
        'pokemail.net',
        'spam4.me',
        'tempmail.com',
        'temp-mail.org',
        'temp-mail.io',
        '10minutemail.com',
        '10minutemail.net',
        'yopmail.com',
        'yopmail.fr',
        'yopmail.net',
        'trashmail.com',
        'trashmail.net',
        'dispostable.com',
        'getnada.com',
        'nada.email',
        'mohmal.com',
        'maildrop.cc',
        'fakeinbox.com',
        'throwawaymail.com',
        'emailondeck.com',
        'mailnesia.com',
        'minutemail.com',
        'burnermail.io',
        'moakt.com',
        'getairmail.com',
        'inboxbear.com',
        'tempr.email',
        'discard.email',
        'dropmail.me',
        'harakirimail.com',
        'mailcatch.com',
        'mytemp.email',
        'tmpmail.org',
        'tmpmail.net',
    ];

    /**
     * Solicita código OTP de 6 dígitos via WhatsApp para entrar/cadastrar cliente na loja.
     */
    public function requestWhatsAppCode(Request $request)
    {
        $validated = $request->validate([
            'whatsapp' => ['required', 'string', 'min:10', 'max:25'],
            'name'     => ['nullable', 'string', 'min:2', 'max:100'],
            'email'    => ['nullable', 'email:rfc', 'max:255'],
        ], [
            'whatsapp.required' => 'Informe seu número de WhatsApp com DDD.',
            'whatsapp.min'      => 'Informe o WhatsApp completo com DDD (ex: 48 99999-9999).',
            'name.min'          => 'Informe seu nome completo.',
            'name.max'          => 'O nome deve ter no máximo 100 caracteres.',
            'email.email'       => 'Informe um e-mail válido.',
        ]);

        $normalized = $this->validateAndNormalizeBrazilWhatsApp($validated['whatsapp']);
        if (!$normalized) {
            return response()->json([
                'success' => false,
                'message' => 'Número de WhatsApp inválido. Digite um DDD brasileiro válido + número (ex: 48 99999-9999).',
            ], 422);
        }

        // Busca cliente existente pelo telefone (apenas clientes; nunca admins/operadores)
        $existingUser = $this->findClientByPhone($normalized);

        if ($existingUser && !empty($existingUser->bloqueado)) {
            return response()->json([
                'success' => false,
                'message' => 'Esta conta está temporariamente bloqueada. Fale com nossa equipe no WhatsApp.',
            ], 403);
        }

        // Se é cliente nova e ainda não informou o nome, solicita nome antes de enviar código
        $providedName = trim((string) ($validated['name'] ?? ''));
        if (!$existingUser && $providedName === '') {
            return response()->json([
                'success'    => true,
                'needs_name' => true,
                'is_new'     => true,
                'message'    => 'Primeira vez por aqui? Informe seu nome para criarmos sua sacolinha!',
            ]);
        }

        if (!$existingUser && $providedName !== '' && !$this->isValidHumanName($providedName)) {
            return response()->json([
                'success' => false,
                'message' => 'Informe um nome válido (sem links, números ou símbolos especiais).',
            ], 422);
        }

        // Se e-mail foi informado para novo cadastro, garante que é válido e não pertence a outra conta
        $providedEmail = strtolower(trim((string) ($validated['email'] ?? '')));
        if (!$existingUser && $providedEmail !== '') {
            if ($this->isDisposableEmail($providedEmail)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Informe um endereço de e-mail pessoal válido.',
                ], 422);
            }

            $emailExists = User::where('email', $providedEmail)->exists();
            if ($emailExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este e-mail já está em uso. Tente entrar usando a aba E-mail e Senha.',
                ], 422);
            }
        }

        // Rate limit suave por número (evita spam de reenvio em menos de 25s)
        $cooldownKey = 'store_otp_cooldown_' . $normalized;
        if (Cache::has($cooldownKey)) {
            return response()->json([
                'success' => false,
                'message' => 'Aguarde alguns segundos antes de solicitar um novo código.',
            ], 429);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $firstName = $existingUser
            ? (trim(explode(' ', trim($existingUser->apelido ?: $existingUser->name))[0] ?? '') ?: 'cliente')
            : (trim(explode(' ', $providedName)[0] ?? '') ?: 'cliente');

        $message = "🛍️ *Minha Mania Brechó*\n\n"
            . "Olá, {$firstName}! Seu código de acesso rápido é:\n\n"
            . "*{$code}*\n\n"
            . "Digite este código no site para entrar na sua sacolinha. _(Válido por 10 minutos)_";

        $sent = false;
        $sendError = null;
        try {
            $evolution = app(EvolutionApiService::class);
            $res = $evolution->sendText($normalized, $message, 500);
            $sent = !empty($res['success']);
            $sendError = $res['error'] ?? null;
        } catch (\Throwable $e) {
            Log::warning('[StoreQuickAuth] Falha ao enviar OTP via Evolution API', [
                'phone' => $normalized,
                'error' => $e->getMessage(),
            ]);
            $sendError = $e->getMessage();
        }

        if (!$sent) {
            Log::warning('[StoreQuickAuth] Evolution API indisponível para OTP', [
                'phone' => $normalized,
                'error' => $sendError,
            ]);

            return response()->json([
                'success'          => false,
                'fallback_email'   => true,
                'message'          => 'Não conseguimos enviar o código pelo WhatsApp neste momento. Use a opção "E-mail e Senha" ou "Criar Conta" abaixo.',
            ], 503);
        }

        Cache::put('store_otp_' . $normalized, [
            'code_hash' => Hash::make($code),
            'user_id'   => $existingUser?->id,
            'name'      => $existingUser ? $existingUser->name : $providedName,
            'email'     => $existingUser ? $existingUser->email : ($providedEmail ?: null),
            'attempts'  => 0,
        ], now()->addMinutes(10));

        Cache::put($cooldownKey, true, now()->addSeconds(25));

        return response()->json([
            'success'    => true,
            'needs_name' => false,
            'is_new'     => !$existingUser,
            'first_name' => $firstName,
            'phone_mask' => $this->maskPhone($normalized),
            'message'    => "Enviamos um código de 6 dígitos para o seu WhatsApp ({$this->maskPhone($normalized)}).",
        ]);
    }

    /**
     * Valida o código OTP, cria o cliente (se novo) e autentica com sessão persistente.
     */
    public function verifyWhatsAppCode(Request $request)
    {
        $validated = $request->validate([
            'whatsapp'    => ['required', 'string', 'min:10', 'max:25'],
            'code'        => ['required', 'string', 'size:6'],
            'redirect_to' => ['nullable', 'string', 'max:500'],
        ], [
            'code.required' => 'Digite o código de 6 dígitos enviado no WhatsApp.',
            'code.size'     => 'O código deve ter exatamente 6 números.',
        ]);

        $normalized = EvolutionApiService::normalizeBrazilPhone($validated['whatsapp']);
        $cacheKey = 'store_otp_' . $normalized;
        $payload = Cache::get($cacheKey);

        if (!$payload) {
            return response()->json([
                'success' => false,
                'message' => 'Código expirado ou não encontrado. Solicite um novo código.',
            ], 422);
        }

        $attempts = (int) ($payload['attempts'] ?? 0);
        if ($attempts >= 5) {
            Cache::forget($cacheKey);
            return response()->json([
                'success' => false,
                'message' => 'Muitas tentativas incorretas. Solicite um novo código.',
            ], 429);
        }

        $cleanCode = preg_replace('/\D+/', '', $validated['code']);
        if (!Hash::check($cleanCode, $payload['code_hash'])) {
            $payload['attempts'] = $attempts + 1;
            Cache::put($cacheKey, $payload, now()->addMinutes(10));

            return response()->json([
                'success' => false,
                'message' => 'Código incorreto. Confira a mensagem no seu WhatsApp e tente novamente.',
            ], 422);
        }

        Cache::forget($cacheKey);

        $user = null;
        if (!empty($payload['user_id'])) {
            $user = User::where('id', $payload['user_id'])
                ->where('role', 'client')
                ->where(function ($q) {
                    $q->whereNull('bloqueado')->orWhere('bloqueado', 0);
                })
                ->first();
        }

        if (!$user) {
            // Re-checa por telefone caso tenha sido cadastrado enquanto aguardava
            $user = $this->findClientByPhone($normalized);
        }

        if (!$user) {
            $name = trim((string) ($payload['name'] ?? 'Cliente Minha Mania'));
            $email = $payload['email'] ?: ("cliente_{$normalized}@minhamania.local");
            if (User::where('email', $email)->exists()) {
                $email = "cliente_{$normalized}_" . Str::lower(Str::random(4)) . '@minhamania.local';
            }

            $user = User::create([
                'brecho_id'     => 1,
                'name'          => $name,
                'email'         => $email,
                'password'      => Hash::make(Str::random(24)),
                'role'          => 'client',
                'phone'         => $normalized,
                'whatsapp'      => $normalized,
                'bloqueado'     => 0,
            ]);
        } else {
            // Garante que o campo whatsapp esteja preenchido no cadastro
            if (empty($user->whatsapp)) {
                $user->whatsapp = $normalized;
                $user->save();
            }
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        $redirectUrl = route('loja.index');
        if (!empty($validated['redirect_to']) && TrackLastVisitedUrl::isNavigableUrl($validated['redirect_to'], $request)) {
            $redirectUrl = TrackLastVisitedUrl::normalizeRelativeUrl($validated['redirect_to'], $request);
        }

        return response()->json([
            'success'      => true,
            'message'      => 'Acesso confirmado! Bem-vinda(o), ' . explode(' ', trim($user->name))[0] . '!',
            'csrf_token'   => csrf_token(),
            'redirect_url' => $redirectUrl,
            'user'         => [
                'id'   => $user->id,
                'name' => $user->name,
            ],
        ]);
    }

    /**
     * Login rápido via e-mail e senha em JSON (para o modal da loja sem recarregar a página).
     */
    public function ajaxEmailLogin(Request $request)
    {
        $credentials = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ], [
            'email.required'    => 'Informe seu e-mail.',
            'email.email'       => 'Informe um e-mail válido.',
            'password.required' => 'Informe sua senha.',
        ]);

        if (!Auth::attempt(array_merge($credentials, ['bloqueado' => 0]), true)) {
            return response()->json([
                'success' => false,
                'message' => 'E-mail ou senha incorretos. Se não lembra a senha, entre usando seu WhatsApp!',
            ], 422);
        }

        $request->session()->regenerate();
        $user = Auth::user();

        return response()->json([
            'success'    => true,
            'message'    => 'Login realizado com sucesso!',
            'csrf_token' => csrf_token(),
            'user'       => [
                'id'   => $user->id,
                'name' => $user->name,
            ],
        ]);
    }

    /**
     * Exibe formulário moderno de criação de conta de cliente (substitui /register quebrado).
     */
    public function showRegisterForm(Request $request)
    {
        if (auth()->check()) {
            return redirect()->route('loja.index');
        }

        $redirectTo = $request->query('redirect_to');
        $formToken = $this->generateFormToken();

        return view('auth.register', compact('redirectTo', 'formToken'));
    }

    /**
     * Cria nova conta de cliente de forma rápida (Nome + WhatsApp + E-mail + Senha),
     * com proteção anti-bot em camadas (honeypot, token temporal assinado, limite por IP,
     * bloqueio de links/spam no nome, validação real de WhatsApp BR e bloqueio de e-mail descartável).
     */
    public function registerClient(Request $request)
    {
        // 1) Proteção anti-bot (honeypot + token assinado + tempo mínimo de preenchimento)
        if ($botReason = $this->validateAntiBotSubmission($request)) {
            Log::warning('[AntiBot] Cadastro bloqueado em /register', [
                'reason'     => $botReason,
                'ip'         => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 200),
                'email'      => Str::limit((string) $request->input('email'), 120),
                'name'       => Str::limit((string) $request->input('name'), 120),
                'whatsapp'   => Str::limit((string) $request->input('whatsapp'), 30),
            ]);

            return back()
                ->withErrors(['name' => 'Não foi possível concluir o cadastro. Atualize a página e tente novamente.'])
                ->withInput($request->except(['password', 'password_confirmation', 'website_url', 'form_token']));
        }

        // 2) Limite de contas criadas por IP (máx. 3 por hora)
        $ipKey = 'register_created_ip_' . sha1((string) $request->ip());
        $createdByIp = (int) Cache::get($ipKey, 0);
        if ($createdByIp >= 3) {
            Log::warning('[AntiBot] Limite de cadastros por IP atingido em /register', [
                'ip'    => $request->ip(),
                'count' => $createdByIp,
            ]);

            return back()
                ->withErrors(['name' => 'Muitas contas foram criadas recentemente a partir desta conexão. Tente novamente mais tarde ou entre pelo WhatsApp.'])
                ->withInput($request->except(['password', 'password_confirmation', 'website_url', 'form_token']));
        }

        // Normaliza e-mail antes da validação (unique case-insensitive consistente)
        if ($request->filled('email')) {
            $request->merge([
                'email' => strtolower(trim((string) $request->input('email'))),
            ]);
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'min:2',
                'max:100',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (!$this->isValidHumanName((string) $value)) {
                        $fail('Informe um nome válido (sem links, números ou símbolos especiais).');
                    }
                },
            ],
            'whatsapp' => [
                'required',
                'string',
                'min:10',
                'max:25',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if ($this->validateAndNormalizeBrazilWhatsApp((string) $value) === null) {
                        $fail('Informe um WhatsApp brasileiro válido com DDD (ex: (48) 99999-9999).');
                    }
                },
            ],
            'email' => [
                'required',
                'string',
                'email:rfc',
                'max:255',
                'unique:users,email',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if ($this->isDisposableEmail((string) $value)) {
                        $fail('Use um endereço de e-mail pessoal válido para criar sua conta.');
                    }
                },
            ],
            'password'    => ['required', 'string', 'min:6', 'confirmed'],
            'redirect_to' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required'      => 'Informe seu nome completo.',
            'name.max'           => 'O nome deve ter no máximo 100 caracteres.',
            'whatsapp.required'  => 'Informe seu WhatsApp com DDD.',
            'whatsapp.min'       => 'Informe seu WhatsApp completo com DDD.',
            'email.required'     => 'Informe seu e-mail.',
            'email.email'        => 'Informe um e-mail válido.',
            'email.unique'       => 'Este e-mail já está cadastrado. Tente entrar com sua conta ou pelo WhatsApp.',
            'password.required'  => 'Crie uma senha de acesso.',
            'password.min'       => 'A senha deve ter no mínimo 6 caracteres.',
            'password.confirmed' => 'A confirmação de senha não confere.',
        ]);

        $normalized = $this->validateAndNormalizeBrazilWhatsApp($validated['whatsapp']);

        $user = User::create([
            'brecho_id' => 1,
            'name'      => trim(preg_replace('/\s+/', ' ', $validated['name'])),
            'email'     => strtolower(trim($validated['email'])),
            'phone'     => $normalized,
            'whatsapp'  => $normalized,
            'role'      => 'client',
            'bloqueado' => 0,
            'password'  => Hash::make($validated['password']),
        ]);

        Cache::put($ipKey, $createdByIp + 1, now()->addHour());

        Auth::login($user, true);
        $request->session()->regenerate();

        $redirectUrl = route('loja.index');
        if (!empty($validated['redirect_to']) && TrackLastVisitedUrl::isNavigableUrl($validated['redirect_to'], $request)) {
            $redirectUrl = TrackLastVisitedUrl::normalizeRelativeUrl($validated['redirect_to'], $request);
        }

        return redirect($redirectUrl)->with('success', 'Conta criada com sucesso! Boas compras na Minha Mania!');
    }

    /**
     * Gera token HMAC assinado com o timestamp de renderização do formulário.
     */
    protected function generateFormToken(?int $timestamp = null): string
    {
        $ts = $timestamp ?? now()->timestamp;
        $sig = hash_hmac('sha256', "register_form|{$ts}", (string) config('app.key'));
        return "{$ts}.{$sig}";
    }

    /**
     * Verifica honeypot e token temporal assinado. Retorna o motivo do bloqueio ou null se legítimo.
     */
    protected function validateAntiBotSubmission(Request $request): ?string
    {
        // Honeypot preenchido indica preenchimento automatizado por bot
        if (trim((string) $request->input('website_url', '')) !== '') {
            return 'honeypot';
        }

        $token = trim((string) $request->input('form_token', ''));
        if ($token === '' || !str_contains($token, '.')) {
            return 'missing_token';
        }

        [$tsRaw, $sig] = explode('.', $token, 2);
        if (!ctype_digit($tsRaw) || $sig === '') {
            return 'malformed_token';
        }

        $expectedSig = hash_hmac('sha256', "register_form|{$tsRaw}", (string) config('app.key'));
        if (!hash_equals($expectedSig, $sig)) {
            return 'invalid_signature';
        }

        $elapsed = now()->timestamp - (int) $tsRaw;
        if ($elapsed < 2) {
            return 'too_fast';
        }

        if ($elapsed > 7200) {
            return 'expired_token';
        }

        return null;
    }

    /**
     * Valida que o nome informado parece um nome real (bloqueia URLs, domínios, spam e símbolos suspeitos).
     */
    protected function isValidHumanName(string $rawName): bool
    {
        $name = trim(preg_replace('/\s+/', ' ', $rawName));
        if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            return false;
        }

        // Bloqueia URLs, protocolos e domínios
        if (preg_match('/(https?:\/\/|ftp:\/\/|www\.)/i', $name)) {
            return false;
        }

        if (preg_match('/\b[a-z0-9-]{2,}\.(com|net|org|cc|ru|xyz|top|info|biz|io|me|ly|click|site|online|shop|vip|co|br|gg|tv|pw|tk|ml|ga|cf|gq|pro|live|club|app|link|store|icu|work|life|world|today|email)\b/i', $name)) {
            return false;
        }

        // Bloqueia palavras típicas de spam automatizado
        if (preg_match('/\b(scam|casino|crypto|viagra|porn|xxx|forex|betting|hack|phishing)\b/i', $name)) {
            return false;
        }

        // Bloqueia sequências de pontos (ex: "..")
        if (str_contains($name, '..')) {
            return false;
        }

        // Permite apenas letras Unicode (com acentos), espaços, apóstrofo, hífen e ponto de abreviação
        if (!preg_match('/^[\p{L}\s\'\’\-\.]+$/u', $name)) {
            return false;
        }

        // Deve começar com letra e conter pelo menos 2 letras
        if (!preg_match('/^\p{L}/u', $name)) {
            return false;
        }

        $letterCount = preg_match_all('/\p{L}/u', $name);
        return $letterCount >= 2;
    }

    /**
     * Valida e normaliza número de WhatsApp brasileiro (55 + DDD oficial + 8 ou 9 dígitos válidos).
     * Retorna o número normalizado (ex: 5548998123456) ou null se inválido.
     */
    protected function validateAndNormalizeBrazilWhatsApp(string $raw): ?string
    {
        $normalized = EvolutionApiService::normalizeBrazilPhone($raw);
        if ($normalized === '' || !str_starts_with($normalized, '55')) {
            return null;
        }

        $len = strlen($normalized);
        if ($len !== 12 && $len !== 13) {
            return null;
        }

        $ddd = substr($normalized, 2, 2);
        if (!in_array($ddd, self::VALID_BRAZIL_DDDS, true)) {
            return null;
        }

        $local = substr($normalized, 4);

        // Celular 9 dígitos: começa com 9 seguido de 1-9
        if (strlen($local) === 9 && !preg_match('/^9[1-9]\d{7}$/', $local)) {
            return null;
        }

        // Número 8 dígitos: primeiro dígito entre 2 e 9
        if (strlen($local) === 8 && !preg_match('/^[2-9]\d{7}$/', $local)) {
            return null;
        }

        // Bloqueia números claramente fictícios (todos os dígitos iguais ou sequências triviais)
        if (preg_match('/^(\d)\1+$/', $local)) {
            return null;
        }

        if (in_array($local, ['12345678', '87654321', '123456789', '987654321', '912345678', '98765432'], true)) {
            return null;
        }

        return $normalized;
    }

    /**
     * Verifica se o e-mail pertence a um domínio descartável/temporário ou .local interno.
     */
    protected function isDisposableEmail(string $email): bool
    {
        $email = strtolower(trim($email));
        $atPos = strrpos($email, '@');
        if ($atPos === false) {
            return true;
        }

        $domain = substr($email, $atPos + 1);
        if ($domain === '' || str_ends_with($domain, '.local')) {
            return true;
        }

        foreach (self::DISPOSABLE_EMAIL_DOMAINS as $blocked) {
            if ($domain === $blocked || str_ends_with($domain, '.' . $blocked)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Localiza cliente por telefone tolerando formatos com/sem DDI 55 e com/sem 9º dígito.
     */
    protected function findClientByPhone(string $normalized): ?User
    {
        $withoutDdi = EvolutionApiService::stripBrazilDdi($normalized);
        $ddd = substr($withoutDdi, 0, 2);
        $local = substr($withoutDdi, 2);

        $candidates = array_unique(array_filter([
            $normalized,
            $withoutDdi,
            // Variante com/sem nono dígito
            strlen($local) === 9 && str_starts_with($local, '9') ? ('55' . $ddd . substr($local, 1)) : null,
            strlen($local) === 9 && str_starts_with($local, '9') ? ($ddd . substr($local, 1)) : null,
            strlen($local) === 8 ? ('55' . $ddd . '9' . $local) : null,
            strlen($local) === 8 ? ($ddd . '9' . $local) : null,
        ]));

        // Busca apenas clientes ativos da matriz (ou sem brecho_id)
        $matches = User::where('role', 'client')
            ->where(function ($q) {
                $q->whereNull('brecho_id')->orWhere('brecho_id', 1);
            })
            ->where(function ($q) use ($candidates) {
                foreach ($candidates as $cand) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(whatsapp, ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') = ?", [$cand])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') = ?", [$cand])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(telefone_principal, ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') = ?", [$cand]);
                }
            })
            ->orderByDesc('id')
            ->get();

        if ($matches->isEmpty()) {
            return null;
        }

        // Prioriza conta não bloqueada
        return $matches->firstWhere('bloqueado', 0) ?? $matches->first();
    }

    protected function maskPhone(string $normalized): string
    {
        $clean = EvolutionApiService::stripBrazilDdi($normalized);
        if (strlen($clean) >= 10) {
            $ddd = substr($clean, 0, 2);
            $last4 = substr($clean, -4);
            return "({$ddd}) *****-{$last4}";
        }
        return $normalized;
    }
}
