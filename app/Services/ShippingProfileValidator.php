<?php

namespace App\Services;

use App\Models\User;

class ShippingProfileValidator
{
    /**
     * Verifica quais dados obrigatórios para emissão de etiqueta/envio estão faltando no cadastro da cliente.
     * Antes de validar, tenta completar automaticamente rua/bairro/cidade/UF pelo CEP (caso já tenha CEP válido).
     *
     * @return array<string, string> mapa chave => rótulo amigável para exibir à cliente
     */
    public static function getMissingFields(?User $user): array
    {
        if (!$user) {
            return [];
        }

        $cepDigits = CepLookupService::normalizeCep($user->cep ?? '');
        if (strlen($cepDigits) === 8) {
            CepLookupService::resolveAddressForUser($user, true);
        }

        $missing = [];

        $nome = trim((string) ($user->name ?? ''));
        $palavrasNome = array_values(array_filter(preg_split('/\s+/', $nome) ?: []));
        if ($nome === '' || str_starts_with($nome, '@') || count($palavrasNome) < 2) {
            $missing['nome_completo'] = 'Nome completo';
        }

        $cpfDigits = preg_replace('/\D+/', '', (string) ($user->cpf ?? ''));
        if (!in_array(strlen($cpfDigits), [11, 14], true)) {
            $missing['cpf'] = 'CPF';
        }

        if (strlen($cepDigits) !== 8) {
            $missing['cep'] = 'CEP';
            if (trim((string) ($user->endereco ?? '')) === '') {
                $missing['endereco'] = 'Endereço (rua)';
            }
            if (trim((string) ($user->numero_endereco ?? '')) === '') {
                $missing['numero_endereco'] = 'Número do endereço (e complemento, se houver)';
            }
        } else {
            if (trim((string) ($user->endereco ?? '')) === '') {
                $missing['endereco'] = 'Rua / Logradouro';
            }
            if (trim((string) ($user->numero_endereco ?? '')) === '') {
                $missing['numero_endereco'] = 'Número do endereço (e complemento, se houver)';
            }
            if (trim((string) ($user->bairro ?? '')) === '') {
                $missing['bairro'] = 'Bairro';
            }
            if (trim((string) ($user->cidade ?? '')) === '' || !CepLookupService::isValidUf($user->estado ?? null)) {
                $missing['cidade_estado'] = 'Cidade e Estado';
            }
        }

        return $missing;
    }

    /**
     * Monta o bloco de solicitação de atualização cadastral para WhatsApp (ou null se o cadastro estiver completo).
     */
    public static function formatWhatsappReminder(?User $user, ?string $portalProfileUrl = null): ?string
    {
        $missing = self::getMissingFields($user);
        if (empty($missing)) {
            return null;
        }

        $bullets = array_map(fn (string $label) => "• {$label}", array_values($missing));

        $msg = "📋 *Atualização de cadastro para o envio:*\n"
            . "Para gerar sua etiqueta sem atraso, faltam no seu cadastro:\n"
            . implode("\n", $bullets) . "\n\n"
            . "Pode mandar esses dados aqui mesmo no chat! 💖";

        if (!empty($portalProfileUrl)) {
            $msg .= "\nOu atualize direto pelo seu perfil (sem senha):\n{$portalProfileUrl}";
        }

        return $msg;
    }
}
