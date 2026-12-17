<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CepLookupService
{
    public const VALID_UFS = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO',
        'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI',
        'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
    ];

    public static function normalizeCep(?string $cep): string
    {
        return preg_replace('/[^0-9]/', '', (string) $cep);
    }

    public static function isValidUf(?string $uf): bool
    {
        $uf = strtoupper(trim((string) $uf));
        return $uf !== '' && in_array($uf, self::VALID_UFS, true);
    }

    /**
     * Consulta CEP no ViaCEP com fallback para BrasilAPI e cache de 30 dias.
     *
     * @return array{endereco:string,bairro:string,cidade:string,estado:string,ibge:string}|null
     */
    public static function lookup(?string $cep): ?array
    {
        $cleanCep = self::normalizeCep($cep);
        if (strlen($cleanCep) !== 8) {
            return null;
        }

        $cacheKey = "cep_lookup_{$cleanCep}";
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && !empty($cached['estado'])) {
            return $cached;
        }

        $http = Http::timeout(3)->acceptJson();
        if (app()->environment('local')) {
            $http = $http->withoutVerifying();
        }

        // 1) ViaCEP
        try {
            $res = $http->get("https://viacep.com.br/ws/{$cleanCep}/json/");
            if ($res->successful()) {
                $data = $res->json();
                if (is_array($data) && empty($data['erro']) && self::isValidUf($data['uf'] ?? null)) {
                    $result = [
                        'endereco' => trim((string) ($data['logradouro'] ?? '')),
                        'bairro'   => trim((string) ($data['bairro'] ?? '')),
                        'cidade'   => trim((string) ($data['localidade'] ?? '')),
                        'estado'   => strtoupper(trim((string) $data['uf'])),
                        'ibge'     => trim((string) ($data['ibge'] ?? '')),
                    ];
                    Cache::put($cacheKey, $result, now()->addDays(30));
                    return $result;
                }
            }
        } catch (\Throwable $e) {
            Log::debug("CepLookupService ViaCEP falhou para {$cleanCep}: " . $e->getMessage());
        }

        // 2) Fallback: BrasilAPI
        try {
            $res = $http->get("https://brasilapi.com.br/api/cep/v1/{$cleanCep}");
            if ($res->successful()) {
                $data = $res->json();
                if (is_array($data) && self::isValidUf($data['state'] ?? null)) {
                    $result = [
                        'endereco' => trim((string) ($data['street'] ?? '')),
                        'bairro'   => trim((string) ($data['neighborhood'] ?? '')),
                        'cidade'   => trim((string) ($data['city'] ?? '')),
                        'estado'   => strtoupper(trim((string) $data['state'])),
                        'ibge'     => '',
                    ];
                    Cache::put($cacheKey, $result, now()->addDays(30));
                    return $result;
                }
            }
        } catch (\Throwable $e) {
            Log::debug("CepLookupService BrasilAPI falhou para {$cleanCep}: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Resolve o endereço completo do destinatário a partir do cadastro + CEP oficial.
     * Corrige automaticamente UF/cidade divergentes ou campos vazios e opcionalmente persiste no User.
     */
    public static function resolveAddressForUser($user, bool $persistToUser = true): array
    {
        $cep = self::normalizeCep($user->cep ?? '');
        $cepData = $cep !== '' ? self::lookup($cep) : null;

        $rua    = trim((string) ($user->endereco ?? ''));
        $numero = trim((string) ($user->numero_endereco ?? ''));
        $bairro = trim((string) ($user->bairro ?? ''));
        $cidade = trim((string) ($user->cidade ?? ''));
        $estado = strtoupper(trim((string) ($user->estado ?? '')));

        $dirty = false;

        if ($cepData) {
            $ufChanged = ($estado !== $cepData['estado']);

            // UF oficial do CEP sempre prevalece (evita erro do Melhor Envio "estado não corresponde ao CEP")
            if ($ufChanged) {
                $estado = $cepData['estado'];
                $user->estado = $estado;
                $dirty = true;
            }

            // Cidade: preenche se vazia ou se o estado cadastrado estava errado/incompatível
            if (($cidade === '' || $ufChanged) && $cepData['cidade'] !== '') {
                $cidade = $cepData['cidade'];
                $user->cidade = $cidade;
                $dirty = true;
            }

            if ($bairro === '' && $cepData['bairro'] !== '') {
                $bairro = $cepData['bairro'];
                $user->bairro = $bairro;
                $dirty = true;
            }

            if ($rua === '' && $cepData['endereco'] !== '') {
                $rua = $cepData['endereco'];
                $user->endereco = $rua;
                $dirty = true;
            }
        } elseif (self::isValidUf($estado) && $estado !== ($user->estado ?? '')) {
            $user->estado = $estado;
            $dirty = true;
        }

        if ($persistToUser && $dirty && method_exists($user, 'saveQuietly') && !empty($user->exists)) {
            try {
                $user->saveQuietly();
            } catch (\Throwable $e) {
                Log::warning('CepLookupService: falha ao atualizar endereço do usuário #' . ($user->id ?? '?') . ': ' . $e->getMessage());
            }
        }

        return [
            'cep'      => $cep,
            'endereco' => $rua !== '' ? $rua : 'Rua Padrão',
            'numero'   => $numero !== '' ? $numero : 'S/N',
            'bairro'   => $bairro !== '' ? $bairro : 'Centro',
            'cidade'   => $cidade !== '' ? $cidade : 'São Paulo',
            'estado'   => self::isValidUf($estado) ? $estado : 'SP',
        ];
    }
}
