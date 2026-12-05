<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use App\Models\Traits\HasSocialHandles;

class Cliente extends Model
{
    use HasFactory, HasSocialHandles;

    protected $table = 'users';

    protected $fillable = [
        // Dados básicos
        'name',
        'nome_cliente', 
        'email',
        'password',
        'role',
        'apelido',
        
        // Documentos
        'cpf',
        'rg',
        
        // Dados pessoais
        'data_nascimento',
        'sexo',
        
        // Endereço
        'endereco',
        'numero_endereco',
        'complemento',
        'bairro',
        'cidade',
        'estado',
        'cep',
        'pais',
        
        // Contatos tradicionais
        'phone',
        'telefone_principal',
        'telefone_2',
        
        // Redes sociais e contatos digitais
        'instagram',
        'whatsapp',
        'tiktok',
        'youtube',
        
        // Dados do cliente
        'codigo_cliente',
        'data_cadastro',
        'observacao_cliente',
        'tipo_cliente',
        'bloqueado',
        'ultima_compra',
        'ultima_visita',
        'total_pedidos',
    ];

    protected $hidden = [
        'password',
        'remember_token', // Manter hidden para segurança
    ];

    protected $casts = [
        // Booleanos
        'bloqueado' => 'boolean',
        'is_admin' => 'boolean',
        
        // Datas
        'data_nascimento' => 'date',
        'data_cadastro' => 'datetime',
        'ultima_compra' => 'datetime',
        'ultima_visita' => 'datetime',
        'email_verified_at' => 'datetime',
        
        // Inteiros
        'codigo_cliente' => 'integer',
        'total_pedidos' => 'integer',
        
        // Hash automático da senha
        'password' => 'hashed',
    ];

    // Valores padrão
    protected $attributes = [
        'role' => 'client',
        'bloqueado' => false,
        'total_pedidos' => 0,
        'pais' => 'Brasil',
    ];

    // ===== RELATIONSHIPS =====

    public function limite()
    {
        return $this->hasOne(ClienteLimite::class, 'user_id');
    }

    public function brechosVinculados()
    {
        return $this->belongsToMany(Brecho::class, 'brecho_clientes', 'user_id', 'brecho_id')
            ->withPivot('origem')
            ->withTimestamps();
    }

    public function sacolinhas()
    {
        return $this->hasMany(Sacolinhas::class, 'user_id');
    }

    // ===== SCOPES =====
    
    public function scopeAtivos($query)
    {
        return $query->where('bloqueado', false);
    }

    public function scopeBloqueados($query)
    {
        return $query->where('bloqueado', true);
    }

    public function scopeClientes($query)
    {
        return $query; // Allow all users (including admins) to be treated as clients
    }

    public function scopePorCidade($query, $cidade)
    {
        return $query->where('cidade', 'like', "%{$cidade}%");
    }

    public function scopePorEstado($query, $estado)
    {
        return $query->where('estado', $estado);
    }

    public function scopeComPedidos($query)
    {
        return $query->where('total_pedidos', '>', 0);
    }

    public function scopeSemPedidos($query)
    {
        return $query->where('total_pedidos', 0);
    }

    public function scopeComInstagram($query)
    {
        return $query->where(function ($q) {
            $q->where(function ($sub) {
                $sub->whereNotNull('instagram')->where('instagram', '!=', '');
            })->orWhereHas('socialHandles', function ($h) {
                $h->where('plataforma', 'instagram');
            });
        });
    }

    public function scopeComWhatsApp($query)
    {
        return $query->whereNotNull('whatsapp')->where('whatsapp', '!=', '');
    }

    public function scopeComTikTok($query)
    {
        return $query->where(function ($q) {
            $q->where(function ($sub) {
                $sub->whereNotNull('tiktok')->where('tiktok', '!=', '');
            })->orWhereHas('socialHandles', function ($h) {
                $h->where('plataforma', 'tiktok');
            });
        });
    }

    public function scopeComYoutube($query)
    {
        return $query->where(function ($q) {
            $q->where(function ($sub) {
                $sub->whereNotNull('youtube')->where('youtube', '!=', '');
            })->orWhereHas('socialHandles', function ($h) {
                $h->where('plataforma', 'youtube');
            });
        });
    }

    public function scopeBuscar($query, $termo)
    {
        $rawTermo = trim($termo);
        if (empty($rawTermo)) return $query;

        $cleanWithoutAt = trim(ltrim($rawTermo, '@'));
        $cleanLower = mb_strtolower($cleanWithoutAt, 'UTF-8');
        $hasLetters = (bool) preg_match('/[a-zA-ZÀ-ÿ]/u', $cleanWithoutAt);
        $onlyDigits = preg_replace('/\D/', '', $rawTermo);
        $cleanAlnum = mb_strtolower(preg_replace('/[^a-zA-Z0-9À-ÿ]/u', '', $cleanWithoutAt), 'UTF-8');
        $words = array_filter(explode(' ', $cleanWithoutAt), fn($w) => mb_strlen(trim($w)) >= 2);

        return $query->where(function($q) use ($rawTermo, $cleanWithoutAt, $cleanLower, $hasLetters, $onlyDigits, $cleanAlnum, $words) {
            // Busca pelo termo completo original e sem @
            $q->where('name', 'like', "%{$rawTermo}%")
              ->orWhere('nome_cliente', 'like', "%{$rawTermo}%")
              ->orWhere('apelido', 'like', "%{$rawTermo}%")
              ->orWhere('email', 'like', "%{$rawTermo}%")
              ->orWhere('instagram', 'like', "%{$rawTermo}%")
              ->orWhere('tiktok', 'like', "%{$rawTermo}%")
              ->orWhere('youtube', 'like', "%{$rawTermo}%");

            if ($cleanWithoutAt !== $rawTermo) {
                $q->orWhere('name', 'like', "%{$cleanWithoutAt}%")
                  ->orWhere('nome_cliente', 'like', "%{$cleanWithoutAt}%")
                  ->orWhere('apelido', 'like', "%{$cleanWithoutAt}%")
                  ->orWhere('instagram', 'like', "%{$cleanWithoutAt}%")
                  ->orWhere('tiktok', 'like', "%{$cleanWithoutAt}%")
                  ->orWhere('youtube', 'like', "%{$cleanWithoutAt}%");
            }

            // Busca nos múltiplos handles sociais (Instagram, TikTok, YouTube)
            if (self::hasSocialHandlesTable()) {
                $q->orWhereHas('socialHandles', function ($h) use ($cleanWithoutAt, $cleanLower, $cleanAlnum) {
                    $h->where('username', 'like', "%{$cleanWithoutAt}%")
                      ->orWhere('username_normalized', 'like', "%{$cleanLower}%");
                    if (mb_strlen($cleanAlnum) >= 3) {
                        $h->orWhere('username_compact', 'like', "%{$cleanAlnum}%");
                    }
                });
            }

            // Busca normalizada ignorando pontos, traços, underscores e espaços (ex: "luzia950" encontra "luzia.950" e vice-versa)
            if (mb_strlen($cleanAlnum) >= 3) {
                $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(name, '')), '.', ''), '_', ''), '-', ''), ' ', '') LIKE ?", ["%{$cleanAlnum}%"])
                  ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(instagram, '')), '.', ''), '_', ''), '-', ''), ' ', '') LIKE ?", ["%{$cleanAlnum}%"])
                  ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(tiktok, '')), '.', ''), '_', ''), '-', ''), ' ', '') LIKE ?", ["%{$cleanAlnum}%"])
                  ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(youtube, '')), '.', ''), '_', ''), '-', ''), ' ', '') LIKE ?", ["%{$cleanAlnum}%"])
                  ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(apelido, '')), '.', ''), '_', ''), '-', ''), ' ', '') LIKE ?", ["%{$cleanAlnum}%"]);
            }

            // Busca por dígitos (WhatsApp, CPF, Código do Cliente, Telefone) APENAS quando a busca não contiver letras
            // (Evita que "luzia950" busque todos os CPFs/telefones com "950")
            if (!$hasLetters && !empty($onlyDigits)) {
                $q->orWhere('whatsapp', 'like', "%{$onlyDigits}%")
                  ->orWhere('phone', 'like', "%{$onlyDigits}%")
                  ->orWhere('telefone_principal', 'like', "%{$onlyDigits}%")
                  ->orWhere('telefone_2', 'like', "%{$onlyDigits}%")
                  ->orWhere('cpf', 'like', "%{$onlyDigits}%")
                  ->orWhere('codigo_cliente', 'like', "%{$onlyDigits}%")
                  ->orWhere('id', $onlyDigits);
            }

            // Se digitou múltiplos nomes (ex: "Adriana Silva"), busca todos os fragmentos no nome
            if (count($words) > 1) {
                $q->orWhere(function($subQ) use ($words) {
                    foreach ($words as $w) {
                        $subQ->where(function($wQ) use ($w) {
                            $wQ->where('name', 'like', "%{$w}%")
                               ->orWhere('nome_cliente', 'like', "%{$w}%")
                               ->orWhere('apelido', 'like', "%{$w}%")
                               ->orWhere('instagram', 'like', "%{$w}%")
                               ->orWhere('tiktok', 'like', "%{$w}%")
                               ->orWhere('youtube', 'like', "%{$w}%");
                            if (self::hasSocialHandlesTable()) {
                                $wQ->orWhereHas('socialHandles', function ($h) use ($w) {
                                    $h->where('username_normalized', 'like', '%' . mb_strtolower($w, 'UTF-8') . '%');
                                });
                            }
                        });
                    }
                });
            }
        });
    }

    // ===== MUTATORS (Formatação na Entrada) =====
    
    public function setCpfAttribute($value)
    {
        $this->attributes['cpf'] = $value ? preg_replace('/\D/', '', $value) : null;
    }

    public function setCepAttribute($value)
    {
        $this->attributes['cep'] = $value ? preg_replace('/\D/', '', $value) : null;
    }

    public function setTelefonePrincipalAttribute($value)
    {
        $this->attributes['telefone_principal'] = $value ? preg_replace('/\D/', '', $value) : null;
    }

    public function setTelefone2Attribute($value)
    {
        $this->attributes['telefone_2'] = $value ? preg_replace('/\D/', '', $value) : null;
    }

    public function setWhatsappAttribute($value)
    {
        $this->attributes['whatsapp'] = $value ? preg_replace('/\D/', '', $value) : null;
    }

    public function setEstadoAttribute($value)
    {
        $this->attributes['estado'] = $value ? strtoupper($value) : null;
    }

    public function setInstagramAttribute($value)
    {
        // Remove @ se o usuário digitou
        $clean = UserSocialHandle::normalizeUsername($value);
        $this->attributes['instagram'] = $clean;
    }

    public function setTiktokAttribute($value)
    {
        // Remove @ se o usuário digitou
        $clean = UserSocialHandle::normalizeUsername($value);
        $this->attributes['tiktok'] = $clean;
    }

    public function setYoutubeAttribute($value)
    {
        // Remove @ inicial se o usuário digitou
        $clean = UserSocialHandle::normalizeUsername($value);
        $this->attributes['youtube'] = $clean;
    }

    // ===== ACCESSORS (Formatação na Saída) =====
    
    public function getNomeCompletoAttribute()
    {
        return $this->nome_cliente ?: $this->name;
    }

    public function getCpfFormatadoAttribute()
    {
        if (!$this->cpf) return null;
        return preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $this->cpf);
    }

    public function getCepFormatadoAttribute()
    {
        if (!$this->cep) return null;
        return preg_replace('/(\d{5})(\d{3})/', '$1-$2', $this->cep);
    }

    public function getTelefonePrincipalFormatadoAttribute()
    {
        if (!$this->telefone_principal) return null;
        $telefone = $this->telefone_principal;
        
        if (strlen($telefone) === 11) {
            return preg_replace('/(\d{2})(\d{5})(\d{4})/', '($1) $2-$3', $telefone);
        } elseif (strlen($telefone) === 10) {
            return preg_replace('/(\d{2})(\d{4})(\d{4})/', '($1) $2-$3', $telefone);
        }
        
        return $telefone;
    }

    public function getTelefone2FormatadoAttribute()
    {
        if (!$this->telefone_2) return null;
        $telefone = $this->telefone_2;
        
        if (strlen($telefone) === 11) {
            return preg_replace('/(\d{2})(\d{5})(\d{4})/', '($1) $2-$3', $telefone);
        } elseif (strlen($telefone) === 10) {
            return preg_replace('/(\d{2})(\d{4})(\d{4})/', '($1) $2-$3', $telefone);
        }
        
        return $telefone;
    }

    public function getWhatsappFormatadoAttribute()
    {
        if (!$this->whatsapp) return null;
        $whatsapp = $this->whatsapp;
        
        if (strlen($whatsapp) === 11) {
            return preg_replace('/(\d{2})(\d{5})(\d{4})/', '($1) $2-$3', $whatsapp);
        } elseif (strlen($whatsapp) === 10) {
            return preg_replace('/(\d{2})(\d{4})(\d{4})/', '($1) $2-$3', $whatsapp);
        }
        
        return $whatsapp;
    }

    public function getInstagramUrlAttribute()
    {
        if (!$this->instagram) return null;
        return 'https://instagram.com/' . $this->instagram;
    }

    public function getTiktokUrlAttribute()
    {
        if (!$this->tiktok) return null;
        return 'https://tiktok.com/@' . $this->tiktok;
    }

    public function getWhatsappUrlAttribute()
    {
        if (!$this->whatsapp) return null;
        return 'https://wa.me/55' . $this->whatsapp;
    }

    public function getIdadeAttribute()
    {
        if (!$this->data_nascimento) return null;
        return $this->data_nascimento->age;
    }

    public function getTempoComClienteAttribute()
    {
        if (!$this->data_cadastro) return null;
        return $this->data_cadastro->diffForHumans();
    }

    public function getStatusAttribute()
    {
        return $this->bloqueado ? 'Bloqueado' : 'Ativo';
    }

    public function getStatusClassAttribute()
    {
        return $this->bloqueado ? 'danger' : 'success';
    }

    // ===== MÉTODOS AUXILIARES =====
    
    public function isAtivo()
    {
        return !$this->bloqueado;
    }

    public function isBloqueado()
    {
        return $this->bloqueado;
    }

    public function bloquear()
    {
        return $this->update(['bloqueado' => true]);
    }

    public function desbloquear()
    {
        return $this->update(['bloqueado' => false]);
    }

    public function temInstagram()
    {
        return !empty($this->instagram);
    }

    public function temWhatsApp()
    {
        return !empty($this->whatsapp);
    }

    public function temTikTok()
    {
        return !empty($this->tiktok);
    }

    public function incrementarPedidos()
    {
        return $this->increment('total_pedidos');
    }

    public function atualizarUltimaCompra()
    {
        return $this->update(['ultima_compra' => now()]);
    }

    public function atualizarUltimaVisita()
    {
        return $this->update(['ultima_visita' => now()]);
    }

    // ===== MÉTODO ESTÁTICO =====
    
    public static function gerarProximoCodigo()
    {
        return static::max('codigo_cliente') + 1;
    }

    public static function buscarPorCodigo($codigo)
    {
        return static::where('codigo_cliente', $codigo)->first();
    }

    public static function buscarPorCpf($cpf)
    {
        $cpfLimpo = preg_replace('/\D/', '', $cpf);
        return static::where('cpf', $cpfLimpo)->first();
    }

    // ===== BOOT METHOD =====
    
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($cliente) {
            // Gerar código automaticamente se não informado
            if (!$cliente->codigo_cliente) {
                $cliente->codigo_cliente = static::gerarProximoCodigo();
            }
            
            // Definir data de cadastro
            if (!$cliente->data_cadastro) {
                $cliente->data_cadastro = now();
            }
            
            // Definir role como client
            $cliente->role = 'client';
        });

        static::created(function ($cliente) {
            \App\Models\Pessoa::firstOrCreate(
                ['user_id' => $cliente->id],
                [
                    'nome'      => $cliente->name,
                    'documento' => $cliente->cpf,
                    'tipo'      => 'cliente_circular',
                ]
            );
        });

        static::updating(function ($cliente) {
            // Atualizar ultima_visita sempre que atualizar
            $cliente->ultima_visita = now();
        });

        static::saved(function ($cliente) {
            $cliente->ensureLegacyColumnsMirroredToHandles();
        });
    }
}
