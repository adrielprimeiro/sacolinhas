<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ItemController;
use App\Models\Live;
use App\Models\LiveMessage;
use App\Models\LiveCodeRequest;
use App\Models\User;
use App\Models\Cliente;
use App\Models\UserSocialHandle;
use App\Models\Item;
use App\Models\Sacolinhas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;

class LiveChatController extends Controller
{
    /**
     * Exibe o painel de controle do chat da live
     */
    public function dashboard(Request $request)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Acesso exclusivo da Matriz.');

        $lives = Live::orderBy('id', 'desc')->limit(30)->get();
        $activeLive = null;
        
        $liveId = $request->query('live_id');
        if ($liveId) {
            $activeLive = Live::find($liveId);
        } else {
            $activeLive = Live::where('ativo', true)->orderBy('id', 'desc')->first()
                ?? Live::orderBy('id', 'desc')->first();
        }

        // Auto-inicia capturas (YouTube API, TikTok Node 3001, Instagram Node 3002) ao abrir uma live ativa
        if ($activeLive && (int) $activeLive->ativo === 1 && is_null($activeLive->encerrada_em)) {
            try {
                app(\App\Services\Live\LiveChatOutboundService::class)->startCapturesForLive($activeLive, true);
            } catch (\Throwable $e) {
                Log::debug('LiveChatController::feed auto-start captures erro: ' . $e->getMessage());
            }
        }

        // Buscar os últimos 5 itens registrados na live ou no brechó para clonagem rápida
        $recentQuickItems = [];
        if ($activeLive && Schema::hasTable('live_items')) {
            $recentQuickItems = DB::table('live_items')
                ->join('items', 'live_items.item_id', '=', 'items.id')
                ->where('live_items.live_id', $activeLive->id)
                ->orderByDesc('live_items.id')
                ->limit(5)
                ->select([
                    'items.id',
                    'items.codigo',
                    'live_items.codigo_live',
                    'items.nome_do_produto',
                    'items.descricao',
                    'items.tamanho',
                    'items.cor',
                    'items.preco',
                    'items.custo',
                ])
                ->get()
                ->toArray();
        }

        if (count($recentQuickItems) < 5) {
            $existingIds = array_filter(array_column($recentQuickItems, 'id'));
            $needed = 5 - count($recentQuickItems);
            $brechoId = auth()->check() && !empty(auth()->user()->brecho_id) ? auth()->user()->brecho_id : 1;
            $fallback = Item::where('brecho_id', $brechoId)
                ->when(!empty($existingIds), function($q) use ($existingIds) {
                    $q->whereNotIn('id', $existingIds);
                })
                ->orderByDesc('id')
                ->limit($needed)
                ->get(['id', 'codigo', 'nome_do_produto', 'descricao', 'tamanho', 'cor', 'preco', 'custo']);

            foreach ($fallback as $it) {
                $recentQuickItems[] = (object) [
                    'id' => $it->id,
                    'codigo' => $it->codigo,
                    'codigo_live' => null,
                    'nome_do_produto' => $it->nome_do_produto,
                    'descricao' => $it->descricao,
                    'tamanho' => $it->tamanho,
                    'cor' => $it->cor,
                    'preco' => $it->preco,
                    'custo' => $it->custo,
                ];
            }
        }

        $recentQuickItems = array_values(array_map(function($it) {
            $desc = $it->descricao ?: $it->nome_do_produto;
            $precoFloat = (float) ($it->preco ?? 0);
            $custoFloat = (float) ($it->custo ?? 0);
            $comissaoPerc = 10;
            if ($precoFloat > 0 && $custoFloat > 0 && $custoFloat < $precoFloat) {
                $comissaoPerc = round((($precoFloat - $custoFloat) / $precoFloat) * 100, 1);
            }
            return [
                'id' => $it->id,
                'codigo' => $it->codigo,
                'codigo_live' => $it->codigo_live ?? null,
                'descricao' => $desc,
                'tamanho' => $it->tamanho ?? '',
                'cor' => $it->cor ?? '',
                'preco' => $precoFloat,
                'preco_fmt' => number_format($precoFloat, 2, ',', '.'),
                'custo' => $custoFloat,
                'custo_fmt' => number_format($custoFloat, 2, ',', '.'),
                'comissao_perc' => $comissaoPerc,
            ];
        }, $recentQuickItems));

        return view('admin.lives.chat_dashboard', compact('lives', 'activeLive', 'recentQuickItems'));
    }

    /**
     * Exibe a tela exclusiva de Bipagem Contínua de QR Code com Pessoas Online
     */
    public function bipagem(Request $request)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Acesso exclusivo da Matriz.');

        $lives = Live::orderBy('id', 'desc')->limit(30)->get();
        $activeLive = null;
        
        $liveId = $request->query('live_id');
        if ($liveId) {
            $activeLive = Live::find($liveId);
        } else {
            $activeLive = Live::where('ativo', true)->orderBy('id', 'desc')->first()
                ?? Live::orderBy('id', 'desc')->first();
        }

        return view('admin.lives.operator_bipagem', compact('lives', 'activeLive'));
    }

    /**
     * Exibe a tela de Contador Gigante de Itens Bipados na Live
     */
    public function contador(Request $request)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Acesso exclusivo da Matriz.');

        $lives = Live::orderBy('id', 'desc')->limit(30)->get();
        $activeLive = null;
        
        $liveId = $request->query('live_id');
        if ($liveId) {
            $activeLive = Live::find($liveId);
        } else {
            $activeLive = Live::where('ativo', true)->orderBy('id', 'desc')->first()
                ?? Live::orderBy('id', 'desc')->first();
        }

        $initialPieceCode = 0;
        $sacolinhasItensCount = 0;
        $initialTotalValue = 0;
        $initialTotalValueFormatted = 'R$ 0,00';
        $initialBipadosCount = 0;
        $lastItem = null;

        if ($activeLive) {
            // Totais reais das sacolinhas da live (Itens Vendidos e Faturamento)
            $sacolinhasTotals = Sacolinhas::withoutGlobalScopes()
                ->where('live_id', $activeLive->id)
                ->where('status', '!=', 'pedido')
                ->selectRaw('COUNT(*) as total_itens, COALESCE(SUM(price * quantity), 0) as total_valor')
                ->first();

            $sacolinhasItensCount = (int) ($sacolinhasTotals->total_itens ?? 0);
            $initialTotalValue = (float) ($sacolinhasTotals->total_valor ?? 0);
            $initialTotalValueFormatted = 'R$ ' . number_format($initialTotalValue, 2, ',', '.');

            if (Schema::hasTable('live_items')) {
                $initialBipadosCount = DB::table('live_items')
                    ->where('live_id', $activeLive->id)
                    ->count();

                $lastRow = DB::table('live_items')
                    ->join('items', 'live_items.item_id', '=', 'items.id')
                    ->where('live_items.live_id', $activeLive->id)
                    ->orderBy('live_items.id', 'desc')
                    ->select('items.codigo', 'items.nome_do_produto', 'items.preco', 'live_items.codigo_live', 'live_items.created_at')
                    ->first();

                if ($lastRow) {
                    $initialPieceCode = $lastRow->codigo_live ?: $lastRow->codigo;
                    $lastItem = [
                        'codigo' => $initialPieceCode,
                        'nome' => $lastRow->nome_do_produto ?: 'Produto',
                        'preco' => 'R$ ' . number_format($lastRow->preco ?? 0, 2, ',', '.'),
                        'hora' => $lastRow->created_at ? date('H:i:s', strtotime($lastRow->created_at)) : ''
                    ];
                } else {
                    $initialPieceCode = $initialBipadosCount;
                }
            }
        }

        return view('admin.lives.contador', compact(
            'lives', 
            'activeLive', 
            'initialPieceCode',
            'sacolinhasItensCount', 
            'initialBipadosCount',
            'initialTotalValue', 
            'initialTotalValueFormatted', 
            'lastItem'
        ));
    }

    /**
     * Retorna os dados em tempo real para o contador gigante
     */
    public function getContadorData(Request $request)
    {
        $liveId = $request->query('live_id');
        $activeLive = null;

        if ($liveId) {
            $activeLive = Live::find($liveId);
        } else {
            $activeLive = Live::where('ativo', true)->orderBy('id', 'desc')->first()
                ?? Live::orderBy('id', 'desc')->first();
        }

        if (!$activeLive) {
            return response()->json([
                'success' => true,
                'live_id' => null,
                'live_name' => 'Nenhuma live selecionada',
                'live_active' => false,
                'piece_code' => 0,
                'count' => 0,
                'total_sacolinhas_itens' => 0,
                'total_bipados' => 0,
                'total_valor' => 0,
                'total_valor_formatado' => 'R$ 0,00',
                'last_item' => null
            ]);
        }

        // Totais das sacolinhas
        $sacolinhasTotals = Sacolinhas::withoutGlobalScopes()
            ->where('live_id', $activeLive->id)
            ->where('status', '!=', 'pedido')
            ->selectRaw('COUNT(*) as total_itens, COALESCE(SUM(price * quantity), 0) as total_valor')
            ->first();

        $sacolinhasItensCount = (int) ($sacolinhasTotals->total_itens ?? 0);
        $totalValue = (float) ($sacolinhasTotals->total_valor ?? 0);
        $totalValueFormatted = 'R$ ' . number_format($totalValue, 2, ',', '.');

        $bipadosCount = 0;
        $lastItem = null;
        if (Schema::hasTable('live_items')) {
            $bipadosCount = DB::table('live_items')
                ->where('live_id', $activeLive->id)
                ->count();

            $lastRow = DB::table('live_items')
                ->join('items', 'live_items.item_id', '=', 'items.id')
                ->where('live_items.live_id', $activeLive->id)
                ->orderBy('live_items.id', 'desc')
                ->select('items.codigo', 'items.nome_do_produto', 'items.preco', 'live_items.codigo_live', 'live_items.created_at')
                ->first();

            if ($lastRow) {
                $lastItem = [
                    'codigo' => $lastRow->codigo_live ?: $lastRow->codigo,
                    'nome' => $lastRow->nome_do_produto ?: 'Produto',
                    'preco' => 'R$ ' . number_format($lastRow->preco ?? 0, 2, ',', '.'),
                    'hora' => $lastRow->created_at ? date('H:i:s', strtotime($lastRow->created_at)) : ''
                ];
            }
        }

        $pieceCode = $lastItem ? $lastItem['codigo'] : $bipadosCount;

        return response()->json([
            'success' => true,
            'live_id' => $activeLive->id,
            'live_name' => $activeLive->nome ?: ('Live #' . $activeLive->id),
            'live_active' => (bool)$activeLive->ativo,
            'piece_code' => $pieceCode,
            'count' => $pieceCode,
            'total_sacolinhas_itens' => $sacolinhasItensCount,
            'total_bipados' => $bipadosCount,
            'total_valor' => $totalValue,
            'total_valor_formatado' => $totalValueFormatted,
            'last_item' => $lastItem
        ]);
    }

    /**
     * Exibe a página exclusiva de visualização do Chat da Transmissão (Modo Leitura / Display)
     */
    public function feed(Request $request)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Acesso exclusivo da Matriz.');

        $lives = Live::orderBy('id', 'desc')->limit(30)->get();
        $activeLive = null;
        
        $liveId = $request->query('live_id');
        if ($liveId) {
            $activeLive = Live::find($liveId);
        } else {
            $activeLive = Live::where('ativo', true)->orderBy('id', 'desc')->first()
                ?? Live::orderBy('id', 'desc')->first();
        }

        // Auto-inicia capturas (YouTube API, TikTok Node 3001, Instagram Node 3002) ao abrir uma live ativa
        if ($activeLive && (int) $activeLive->ativo === 1 && is_null($activeLive->encerrada_em)) {
            try {
                app(\App\Services\Live\LiveChatOutboundService::class)->startCapturesForLive($activeLive, true);
            } catch (\Throwable $e) {
                Log::debug('LiveChatController::feed auto-start captures erro: ' . $e->getMessage());
            }
        }

        $linkedLiveItems = [];
        if ($activeLive && Schema::hasTable('live_items')) {
            $hasCodigoLiveCol = Schema::hasColumn('live_items', 'codigo_live');
            $query = DB::table('live_items')
                ->join('items', 'live_items.item_id', '=', 'items.id')
                ->leftJoin('users', 'live_items.user_id', '=', 'users.id')
                ->where('live_items.live_id', $activeLive->id)
                ->orderBy('live_items.id', 'desc');

            $selects = [
                'live_items.id as live_item_id',
                'live_items.created_at as linked_at',
                'items.id as item_id',
                'items.codigo',
                'items.nome_do_produto',
                'items.descricao',
                'items.tamanho',
                'items.marca',
                'items.cor',
                'items.preco'
            ];
            $hasBuyerCols = Schema::hasColumn('live_items', 'buyer_username');
            $hasVideoCutCols = Schema::hasColumn('live_items', 'video_cut_path');
            if ($hasCodigoLiveCol) {
                $selects[] = 'live_items.codigo_live';
            }
            if ($hasBuyerCols) {
                $selects[] = 'live_items.user_id as buyer_user_id';
                $selects[] = 'live_items.buyer_username';
                $selects[] = 'live_items.buyer_name';
                $selects[] = 'live_items.live_message_id';
                $selects[] = 'users.phone as buyer_phone';
                $selects[] = 'users.whatsapp as buyer_whatsapp';
                $selects[] = 'users.telefone_principal as buyer_telefone_principal';
            }
            if ($hasVideoCutCols) {
                $selects[] = 'live_items.video_cut_path';
                $selects[] = 'live_items.video_cut_filename';
                $selects[] = 'live_items.video_cut_duration';
                $selects[] = 'live_items.video_cut_status';
                $selects[] = 'live_items.video_cut_started_at';
                $selects[] = 'live_items.video_cut_finished_at';
                $selects[] = 'live_items.video_cut_trigger';
            }

            $rows = $query->select($selects)->get();
            $totalCount = $rows->count();
            $appearancesMap = $this->getItemLiveAppearancesMap($rows->pluck('item_id')->all(), (int) $activeLive->id);

            // Buscar sacolinhas ativas desta live para suportar múltiplos compradores por peça (ex: Melissas com estoque)
            $liveSacolinhas = DB::table('sacolinhas')
                ->join('users', 'sacolinhas.user_id', '=', 'users.id')
                ->where('sacolinhas.live_id', $activeLive->id)
                ->where('sacolinhas.status', '!=', 'pedido')
                ->select(
                    'sacolinhas.id as sacolinha_id',
                    'sacolinhas.item_id',
                    'sacolinhas.user_id',
                    'sacolinhas.quantity',
                    'sacolinhas.price',
                    'users.name as buyer_name',
                    'users.whatsapp as buyer_whatsapp',
                    'users.phone as buyer_phone',
                    'users.telefone_principal as buyer_telefone_principal',
                    'users.instagram as buyer_instagram',
                    'users.tiktok as buyer_tiktok',
                    'users.youtube as buyer_youtube'
                )
                ->get()
                ->groupBy('item_id');

            $sacBuyerIds = $liveSacolinhas->flatten(1)->pluck('user_id')->filter()->unique()->values()->all();
            $buyerHandlesMap = $this->loadSocialHandlesMapForUserIds($sacBuyerIds);

            $linkedLiveItems = $rows->values()->map(function($row, $index) use ($totalCount, $hasCodigoLiveCol, $hasBuyerCols, $hasVideoCutCols, $liveSacolinhas, $buyerHandlesMap, $activeLive, $appearancesMap) {
                // Como está ordenado desc (mais recente primeiro), o número sequencial padrão 101+ é 100 + (totalCount - index)
                $seqNumber = (string)(100 + ($totalCount - $index));
                $liveCode = ($hasCodigoLiveCol && !empty($row->codigo_live)) ? $row->codigo_live : $seqNumber;

                // Montar lista de compradores desta peça a partir das sacolinhas
                $itemSacolinhas = $liveSacolinhas->get($row->item_id, collect());
                $buyersList = [];
                $seenBuyerUserIds = [];
                $seenBuyerUsernames = [];

                foreach ($itemSacolinhas as $sac) {
                    $phone = $sac->buyer_whatsapp ?: ($sac->buyer_phone ?: ($sac->buyer_telefone_principal ?: null));
                    
                    // Se a peça foi vinculada a um username específico (IG principal, IG secundário, TikTok ou YouTube), preserva o username correto daquela venda
                    $cleanRowUser = ($hasBuyerCols && !empty($row->buyer_username)) ? mb_strtolower(trim(ltrim($row->buyer_username, '@')), 'UTF-8') : null;
                    $cleanIg = !empty($sac->buyer_instagram) ? mb_strtolower(trim(ltrim($sac->buyer_instagram, '@')), 'UTF-8') : null;
                    $cleanTt = !empty($sac->buyer_tiktok) ? mb_strtolower(trim(ltrim($sac->buyer_tiktok, '@')), 'UTF-8') : null;
                    $cleanYt = !empty($sac->buyer_youtube) ? mb_strtolower(trim(ltrim($sac->buyer_youtube, '@')), 'UTF-8') : null;
                    $userHandles = $buyerHandlesMap[(int) $sac->user_id] ?? ['instagram' => [], 'tiktok' => [], 'youtube' => [], 'all_map' => []];

                    $uname = null;
                    if ($cleanRowUser && isset($userHandles['all_map'][$cleanRowUser])) {
                        $uname = $userHandles['all_map'][$cleanRowUser];
                    } elseif ($cleanRowUser && ($cleanRowUser === $cleanYt)) {
                        $uname = $sac->buyer_youtube;
                    } elseif ($cleanRowUser && ($cleanRowUser === $cleanTt)) {
                        $uname = $sac->buyer_tiktok;
                    } elseif ($cleanRowUser && ($cleanRowUser === $cleanIg)) {
                        $uname = $sac->buyer_instagram;
                    } else {
                        $uname = $sac->buyer_instagram ?: ($sac->buyer_tiktok ?: ($sac->buyer_youtube ?: ($sac->buyer_name ?: 'cliente')));
                    }
                    $uname = trim(ltrim((string) $uname, '@'));

                    // Evita duplicar se a mesma usuária já estiver na lista (ex: por user_id)
                    if ($sac->user_id && in_array((int)$sac->user_id, $seenBuyerUserIds, true)) {
                        continue;
                    }
                    if ($sac->user_id) {
                        $seenBuyerUserIds[] = (int)$sac->user_id;
                    }
                    $seenBuyerUsernames[] = mb_strtolower($uname, 'UTF-8');
                    if ($cleanIg) $seenBuyerUsernames[] = $cleanIg;
                    if ($cleanTt) $seenBuyerUsernames[] = $cleanTt;
                    if ($cleanYt) $seenBuyerUsernames[] = $cleanYt;
                    foreach (array_keys($userHandles['all_map']) as $hNorm) {
                        $seenBuyerUsernames[] = $hNorm;
                    }

                    $buyersList[] = [
                        'sacolinhaId' => $sac->sacolinha_id,
                        'userId' => $sac->user_id,
                        'username' => $uname,
                        'displayName' => $sac->buyer_name ?: $uname,
                        'phone' => $phone,
                        'hasPhone' => !empty($phone),
                        'quantity' => (int)($sac->quantity ?? 1),
                        'liveMessageId' => null,
                        'instagram' => $cleanIg,
                        'tiktok' => $cleanTt,
                        'youtube' => $cleanYt,
                        'handles' => array_keys($userHandles['all_map'])
                    ];
                }

                // Se houver comprador em live_items (ex: cliente sem telefone cadastrado que ainda não virou sacolinha)
                if ($hasBuyerCols && !empty($row->buyer_username)) {
                    $cleanRowUser = mb_strtolower(trim(ltrim($row->buyer_username, '@')), 'UTF-8');
                    $rowBuyerUserId = $row->buyer_user_id ? (int)$row->buyer_user_id : null;

                    $alreadyInList = false;
                    if ($rowBuyerUserId && in_array($rowBuyerUserId, $seenBuyerUserIds, true)) {
                        $alreadyInList = true;
                    } elseif (in_array($cleanRowUser, $seenBuyerUsernames, true)) {
                        $alreadyInList = true;
                    } else {
                        $alreadyInList = collect($buyersList)->contains(function($b) use ($cleanRowUser, $rowBuyerUserId) {
                            if ($rowBuyerUserId && !empty($b['userId']) && (int)$b['userId'] === $rowBuyerUserId) return true;
                            if (mb_strtolower(trim(ltrim($b['username'] ?? '', '@')), 'UTF-8') === $cleanRowUser) return true;
                            if (!empty($b['instagram']) && $b['instagram'] === $cleanRowUser) return true;
                            if (!empty($b['tiktok']) && $b['tiktok'] === $cleanRowUser) return true;
                            if (!empty($b['youtube']) && $b['youtube'] === $cleanRowUser) return true;
                            if (!empty($b['handles']) && in_array($cleanRowUser, $b['handles'], true)) return true;
                            return false;
                        });
                    }

                    if (!$alreadyInList) {
                        $bPhone = $row->buyer_whatsapp ?: ($row->buyer_phone ?: ($row->buyer_telefone_principal ?: null));
                        $buyersList[] = [
                            'sacolinhaId' => null,
                            'userId' => $row->buyer_user_id,
                            'username' => ltrim($row->buyer_username, '@'),
                            'displayName' => $row->buyer_name ?: ltrim($row->buyer_username, '@'),
                            'phone' => $bPhone,
                            'hasPhone' => !empty($bPhone),
                            'quantity' => 1,
                            'liveMessageId' => $row->live_message_id ?? null
                        ];
                    }
                }

                $primaryBuyer = !empty($buyersList) ? $buyersList[0] : null;
                $buyerPhone = $primaryBuyer ? $primaryBuyer['phone'] : null;

                return [
                    'id' => 'scan_db_' . $row->live_item_id,
                    'itemId' => $row->item_id,
                    'code' => $row->codigo,
                    'liveCode' => $liveCode,
                    'liveAppearancesCount' => max(1, (int) ($appearancesMap[$row->item_id] ?? 1)),
                    'buyers' => $buyersList,
                    'buyerUserId' => $primaryBuyer ? $primaryBuyer['userId'] : ($hasBuyerCols ? ($row->buyer_user_id ?? null) : null),
                    'buyerUsername' => $primaryBuyer ? $primaryBuyer['username'] : ($hasBuyerCols ? ($row->buyer_username ?? null) : null),
                    'buyerName' => $primaryBuyer ? $primaryBuyer['displayName'] : ($hasBuyerCols ? ($row->buyer_name ?? null) : null),
                    'buyerPhone' => $buyerPhone,
                    'hasPhone' => !empty($buyerPhone),
                    'liveMessageId' => $primaryBuyer ? ($primaryBuyer['liveMessageId'] ?? null) : ($hasBuyerCols ? ($row->live_message_id ?? null) : null),
                    'videoCutPath' => $hasVideoCutCols ? ($row->video_cut_path ?? null) : null,
                    'videoCutFilename' => $hasVideoCutCols ? ($row->video_cut_filename ?? null) : null,
                    'videoCutDuration' => $hasVideoCutCols ? ($row->video_cut_duration ?? null) : null,
                    'videoCutStatus' => $hasVideoCutCols ? ($row->video_cut_status ?? null) : null,
                    'videoCutStartedAt' => $hasVideoCutCols ? ($row->video_cut_started_at ?? null) : null,
                    'videoCutFinishedAt' => $hasVideoCutCols ? ($row->video_cut_finished_at ?? null) : null,
                    'videoCutTrigger' => $hasVideoCutCols ? ($row->video_cut_trigger ?? null) : null,
                    'productName' => $row->nome_do_produto ?: 'Sem Nome',
                    'productDetails' => $row->descricao ?? '',
                    'tamanho' => $row->tamanho ?? '',
                    'marca' => $row->marca ?? '',
                    'cor' => $row->cor ?? '',
                    'productPrice' => 'R$ ' . number_format(($activeLive && $activeLive->tipo_live === 'precinho') ? round(($row->preco ?? 0) * 0.5, 2) : ($row->preco ?? 0), 2, ',', '.'),
                    'preco' => ($activeLive && $activeLive->tipo_live === 'precinho') ? round(($row->preco ?? 0) * 0.5, 2) : ($row->preco ?? 0),
                    'originalPrice' => $row->preco,
                    'isPrecinho' => ($activeLive && $activeLive->tipo_live === 'precinho'),
                    'time' => $row->linked_at ? date('H:i:s', strtotime($row->linked_at)) : '',
                    'source' => 'live'
                ];
            });
        }

        $sacolinhasItensCount = 0;
        $initialTotalValue = 0.0;
        $initialTotalValueFormatted = 'R$ 0,00';
        $nextSeqCode = '101';
        $initialBipadosCount = $linkedLiveItems->count();
        $initialTaxaConversao = null;
        $initialDuracaoFormatada = '0m';
        $initialDuracaoMinutos = 0;
        $initialPrecoHora = 0.0;
        $initialPrecoHoraFormatted = 'R$ 0,00/h';
        $liveStartedAtIso = null;
        $liveEndedAtIso = null;

        if ($activeLive) {
            $sacolinhasTotals = Sacolinhas::withoutGlobalScopes()
                ->where('live_id', $activeLive->id)
                ->where('status', '!=', 'pedido')
                ->selectRaw('COUNT(*) as total_itens, COALESCE(SUM(price * quantity), 0) as total_valor')
                ->first();

            $sacolinhasItensCount = (int) ($sacolinhasTotals->total_itens ?? 0);
            $initialTotalValue = (float) ($sacolinhasTotals->total_valor ?? 0);
            $initialTotalValueFormatted = 'R$ ' . number_format($initialTotalValue, 2, ',', '.');
            $nextSeqCode = $this->getNextCodigoLive($activeLive->id);

            if ($initialBipadosCount > 0) {
                $initialTaxaConversao = round(($sacolinhasItensCount / $initialBipadosCount) * 100, 1);
            }

            $durationMetrics = $this->computeLiveDurationAndRate($activeLive, $initialTotalValue);
            $initialDuracaoMinutos = $durationMetrics['duracao_minutos'];
            $initialDuracaoFormatada = $durationMetrics['duracao_formatada'];
            $initialPrecoHora = $durationMetrics['preco_hora'];
            $initialPrecoHoraFormatted = 'R$ ' . number_format($initialPrecoHora, 2, ',', '.') . '/h';
            $liveStartedAtIso = $durationMetrics['started_at_iso'];
            $liveEndedAtIso = $durationMetrics['ended_at_iso'];
        }

        return view('admin.lives.chat_feed', compact(
            'lives',
            'activeLive',
            'linkedLiveItems',
            'sacolinhasItensCount',
            'initialTotalValue',
            'initialTotalValueFormatted',
            'nextSeqCode',
            'initialBipadosCount',
            'initialTaxaConversao',
            'initialDuracaoMinutos',
            'initialDuracaoFormatada',
            'initialPrecoHora',
            'initialPrecoHoraFormatted',
            'liveStartedAtIso',
            'liveEndedAtIso'
        ));
    }

    /**
     * Calcula duração da live e preço por hora com a mesma regra do Dashboard das Lives.
     */
    protected function computeLiveDurationAndRate($live, float $totalValor): array
    {
        $duracaoMinutos = 0;
        $duracaoFormatada = '0m';
        $startedAtIso = null;
        $endedAtIso = null;

        if ($live && !empty($live->created_at)) {
            $inicio = $live->created_at instanceof \Carbon\Carbon
                ? $live->created_at->copy()
                : \Carbon\Carbon::parse($live->created_at);
            $startedAtIso = $inicio->toIso8601String();

            $fim = !empty($live->encerrada_em)
                ? ($live->encerrada_em instanceof \Carbon\Carbon ? $live->encerrada_em->copy() : \Carbon\Carbon::parse($live->encerrada_em))
                : null;

            if ($fim) {
                $endedAtIso = $fim->toIso8601String();
            } else {
                if ((int) ($live->ativo ?? 0) === 1) {
                    $fim = now();
                } else {
                    $upd = !empty($live->updated_at)
                        ? ($live->updated_at instanceof \Carbon\Carbon ? $live->updated_at->copy() : \Carbon\Carbon::parse($live->updated_at))
                        : $inicio->copy();
                    $diffH = $inicio->diffInHours($upd);
                    if ($diffH > 14) {
                        $lastSac = DB::table('sacolinhas')->where('live_id', $live->id)->max('created_at');
                        $fim = $lastSac ? \Carbon\Carbon::parse($lastSac) : $inicio->copy()->addHours(2);
                    } else {
                        $fim = $upd;
                    }
                    $endedAtIso = $fim->toIso8601String();
                }
            }

            $duracaoMinutos = max(0, (int) round($inicio->diffInMinutes($fim)));
            $horas = (int) floor($duracaoMinutos / 60);
            $resto = $duracaoMinutos % 60;
            $duracaoFormatada = $horas > 0 ? sprintf('%dh %02dm', $horas, $resto) : "{$duracaoMinutos}m";
        }

        $horasFrac = $duracaoMinutos > 0 ? ($duracaoMinutos / 60) : 0.0;
        $precoHora = $horasFrac > 0 ? ($totalValor / $horasFrac) : 0.0;

        return [
            'duracao_minutos' => $duracaoMinutos,
            'duracao_formatada' => $duracaoFormatada,
            'preco_hora' => round($precoHora, 2),
            'started_at_iso' => $startedAtIso,
            'ended_at_iso' => $endedAtIso,
        ];
    }

    /**
     * Carrega em lote todos os handles sociais (Instagram, TikTok, YouTube) de um conjunto de user_ids.
     */
    protected function loadSocialHandlesMapForUserIds(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (empty($ids) || !User::hasSocialHandlesTable()) {
            return [];
        }

        $rows = UserSocialHandle::whereIn('user_id', $ids)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get(['user_id', 'plataforma', 'username', 'username_normalized']);

        $map = [];
        foreach ($rows as $row) {
            $uid = (int) $row->user_id;
            if (!isset($map[$uid])) {
                $map[$uid] = [
                    'instagram' => [],
                    'tiktok' => [],
                    'youtube' => [],
                    'all_map' => [],
                ];
            }
            $plat = UserSocialHandle::normalizePlatform($row->plataforma);
            $map[$uid][$plat][] = $row->username;
            $norm = $row->username_normalized ?: UserSocialHandle::normalizeKey($row->username);
            if ($norm && !isset($map[$uid]['all_map'][$norm])) {
                $map[$uid]['all_map'][$norm] = $row->username;
            }
        }

        return $map;
    }

    /**
     * Retorna um mapa [item_id => quantidade_de_lives] indicando em quantas lives
     * distintas cada item já apareceu até a live informada (incluindo ela).
     */
    protected function getItemLiveAppearancesMap(array $itemIds, int $upToLiveId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        if (empty($ids)) {
            return [];
        }

        return DB::table('live_items')
            ->whereIn('item_id', $ids)
            ->where('live_id', '<=', $upToLiveId)
            ->select('item_id', DB::raw('COUNT(DISTINCT live_id) as appearances'))
            ->groupBy('item_id')
            ->pluck('appearances', 'item_id')
            ->map(fn($v) => (int) $v)
            ->toArray();
    }

    /**
     * Retorna o próximo código sequencial de 3 dígitos (101+) para a live
     */
    protected function getNextCodigoLive($liveId): string
    {
        $maxNumeric = DB::table('live_items')
            ->where('live_id', $liveId)
            ->whereNotNull('codigo_live')
            ->whereRaw("codigo_live REGEXP '^[0-9]+$'")
            ->selectRaw('MAX(CAST(codigo_live AS UNSIGNED)) as max_code')
            ->value('max_code');

        if ($maxNumeric && (int)$maxNumeric >= 101) {
            return (string)((int)$maxNumeric + 1);
        }

        return '101';
    }

    /**
     * Vincula um item bipado à live atual e registra o código específico da live
     */
    public function linkItemLive(Request $request)
    {
        $request->validate([
            'live_id' => 'required|exists:lives,id',
            'item_id' => 'nullable|exists:items,id',
            'code' => 'nullable|string',
            'codigo_live' => 'nullable|string'
        ]);

        $liveId = $request->input('live_id');
        $itemId = $request->input('item_id');
        $codigoLive = trim((string) $request->input('codigo_live'));
        $liveBrechoId = DB::table('lives')->where('id', $liveId)->value('brecho_id') ?? 1;

        if (!$itemId && $request->filled('code')) {
            $code = trim($request->input('code'));
            $cleanCode = ltrim($code, '#');
            $cleanCode = trim($cleanCode);

            $item = Item::where(function ($q) use ($liveBrechoId) {
                    $q->where('brecho_id', $liveBrechoId)
                      ->orWhereNull('brecho_id');
                })
                ->where(function ($q) use ($code, $cleanCode) {
                    $q->where('codigo', $code)
                      ->orWhere('codigo', $cleanCode)
                      ->orWhere('codigo', mb_strtoupper($code, 'UTF-8'))
                      ->orWhere('codigo', mb_strtoupper($cleanCode, 'UTF-8'))
                      ->orWhere('codigo', mb_strtolower($code, 'UTF-8'))
                      ->orWhere('codigo', mb_strtolower($cleanCode, 'UTF-8'))
                      ->orWhere('id', is_numeric($cleanCode) ? (int)$cleanCode : (is_numeric($code) ? (int)$code : -1));
                })
                ->first();
            if ($item) {
                $itemId = $item->id;
            }
        }

        if (!$itemId) {
            return response()->json([
                'success' => false,
                'message' => 'Item não encontrado para vincular à live.'
            ], 404);
        }

        // Verificar se o item já existe nesta live
        $existingLiveItem = Schema::hasTable('live_items') 
            ? DB::table('live_items')->where('live_id', $liveId)->where('item_id', $itemId)->first()
            : null;
        $isAlreadyInLive = (bool)$existingLiveItem;

        // Auto-atribuir código sequencial da live se não foi enviado (padrão 101+)
        if (empty($codigoLive) && Schema::hasColumn('live_items', 'codigo_live')) {
            if ($existingLiveItem && !empty($existingLiveItem->codigo_live)) {
                $codigoLive = $existingLiveItem->codigo_live;
            } else {
                $codigoLive = $this->getNextCodigoLive($liveId);
            }
        }

        $item = Item::find($itemId);
        $origem = $item->localizacao;

        // Verificar se este codigo_live já existe em outro item desta mesma live
        $duplicateWarning = null;
        if (!empty($codigoLive) && Schema::hasColumn('live_items', 'codigo_live')) {
            $duplicate = DB::table('live_items')
                ->join('items', 'live_items.item_id', '=', 'items.id')
                ->where('live_items.live_id', $liveId)
                ->where('live_items.item_id', '!=', $itemId)
                ->whereRaw('LOWER(TRIM(live_items.codigo_live)) = ?', [mb_strtolower($codigoLive, 'UTF-8')])
                ->select('items.id as item_id', 'items.codigo', 'items.nome_do_produto', 'live_items.codigo_live')
                ->first();

            if ($duplicate) {
                $duplicateWarning = [
                    'item_id' => $duplicate->item_id,
                    'code' => $duplicate->codigo,
                    'name' => $duplicate->nome_do_produto,
                    'codigo_live' => $duplicate->codigo_live
                ];
            }
        }

        $updateData = [
            'status_movimentacao' => 'enviado',
            'updated_at' => now(),
        ];
        if (!$existingLiveItem) {
            $updateData['created_at'] = now();
        }
        if (Schema::hasColumn('live_items', 'codigo_live')) {
            $updateData['codigo_live'] = $codigoLive ?: null;
        }
        if ($origem && strtolower($origem) !== 'live') {
            $updateData['localizacao_origem'] = $origem;
        }

        DB::table('live_items')->updateOrInsert(
            ['live_id' => $liveId, 'item_id' => $itemId],
            $updateData
        );

        if (strtolower($item->localizacao ?? '') !== 'live' && strtolower($item->localizacao ?? '') !== 'sacolinha') {
            $item->localizacao = 'Live';
            $item->save();
        }

        $sacolinhasTotals = Sacolinhas::withoutGlobalScopes()
            ->where('live_id', $liveId)
            ->where('status', '!=', 'pedido')
            ->selectRaw('COUNT(*) as total_itens, COALESCE(SUM(price * quantity), 0) as total_valor')
            ->first();

        $totalLiveItems = (int) ($sacolinhasTotals->total_itens ?? 0);
        $totalLiveValue = (float) ($sacolinhasTotals->total_valor ?? 0);
        $totalLiveValueFormatted = 'R$ ' . number_format($totalLiveValue, 2, ',', '.');
        $totalBipadosCount = DB::table('live_items')->where('live_id', $liveId)->count();
        $appearancesCount = max(1, (int) DB::table('live_items')
            ->where('item_id', $itemId)
            ->where('live_id', '<=', (int) $liveId)
            ->distinct('live_id')
            ->count('live_id'));

        $message = $isAlreadyInLive 
            ? "Produto já cadastrado na live! Código Live: #{$codigoLive}"
            : ($duplicateWarning 
                ? "Atenção: O código de live '{$codigoLive}' já está em uso na peça #{$duplicateWarning['code']}!" 
                : 'Item vinculado à live com sucesso!');

        $liveObjLink = Live::find($liveId);
        $isPrecinhoLink = ($liveObjLink && $liveObjLink->tipo_live === 'precinho');
        $effectivePriceLink = $isPrecinhoLink ? round(($item->preco ?? 0) * 0.5, 2) : ($item->preco ?? 0);

        return response()->json([
            'success' => true,
            'is_already_in_live' => $isAlreadyInLive,
            'message' => $message,
            'duplicate_warning' => $duplicateWarning,
            'data' => [
                'item_id' => $itemId,
                'live_id' => $liveId,
                'codigo_live' => $codigoLive,
                'live_appearances_count' => $appearancesCount,
                'code' => $item->codigo,
                'name' => $item->nome_do_produto ?: 'Produto',
                'price' => 'R$ ' . number_format($effectivePriceLink, 2, ',', '.'),
                'raw_price' => $effectivePriceLink,
                'original_price' => $item->preco,
                'is_precinho' => $isPrecinhoLink,
                'total_count' => $codigoLive ?: $item->codigo,
                'piece_code' => $codigoLive ?: $item->codigo,
                'total_sacolinhas_itens' => $totalLiveItems,
                'total_bipados' => $totalBipadosCount,
                'total_valor' => $totalLiveValue,
                'total_valor_formatado' => $totalLiveValueFormatted,
                'is_already_in_live' => $isAlreadyInLive,
                'buyer_username' => $existingLiveItem->buyer_username ?? null,
                'buyer_name' => $existingLiveItem->buyer_name ?? null,
                'hora' => date('H:i:s')
            ]
        ]);
    }

    /**
     * Remove a vinculação de um item com a live atual
     */
    public function unlinkItemLive(Request $request)
    {
        $request->validate([
            'live_id' => 'required|exists:lives,id',
            'item_id' => 'nullable|exists:items,id',
            'code' => 'nullable|string'
        ]);

        $liveId = $request->input('live_id');
        $itemId = $request->input('item_id');
        $liveBrechoId = DB::table('lives')->where('id', $liveId)->value('brecho_id') ?? 1;

        if (!$itemId && $request->filled('code')) {
            $code = trim($request->input('code'));
            $cleanCode = ltrim($code, '#');
            $cleanCode = trim($cleanCode);

            $item = Item::where('brecho_id', $liveBrechoId)
                ->where(function ($q) use ($code, $cleanCode) {
                    $q->where('codigo', $code)
                      ->orWhere('codigo', $cleanCode)
                      ->orWhere('codigo', mb_strtoupper($code, 'UTF-8'))
                      ->orWhere('codigo', mb_strtoupper($cleanCode, 'UTF-8'))
                      ->orWhere('codigo', mb_strtolower($code, 'UTF-8'))
                      ->orWhere('codigo', mb_strtolower($cleanCode, 'UTF-8'))
                      ->orWhere('id', is_numeric($code) ? (int)$code : (is_numeric($cleanCode) ? (int)$cleanCode : -1));
                })
                ->first();
            if ($item) {
                $itemId = $item->id;
            }
        }

        if ($itemId) {
            if (Schema::hasTable('live_items')) {
                DB::table('live_items')
                    ->where('live_id', $liveId)
                    ->where('item_id', $itemId)
                    ->delete();
            }

            // Remove da sacolinha e retorna o status do item para disponível
            DB::table('sacolinhas')->where('item_id', $itemId)->delete();
            Item::where('id', $itemId)->update(['status' => 'disponivel', 'localizacao' => 'Estoque']);

            return response()->json([
                'success' => true,
                'message' => 'Item removido da live e da sacolinha com sucesso.'
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Item não encontrado para desvincular.'
        ], 404);
    }

    /**
     * Atualiza o preço de uma peça bipada na live (e na sacolinha se estiver vinculada)
     */
    public function updateItemPrice(Request $request)
    {
        $request->validate([
            'live_id' => 'nullable',
            'item_id' => 'nullable',
            'code' => 'nullable|string',
            'codigo_live' => 'nullable|string',
            'price' => 'required'
        ]);

        $liveId = $request->filled('live_id') ? (int)$request->input('live_id') : null;
        $itemId = $request->filled('item_id') ? (int)$request->input('item_id') : null;
        $code = $request->filled('code') ? trim((string)$request->input('code')) : null;
        $codigoLive = $request->filled('codigo_live') ? trim((string)$request->input('codigo_live')) : null;
        $rawPrice = $request->input('price');

        // Formata o preço recebido (suporta "45,00", "45.00", "R$ 45,00", etc)
        $cleanPrice = preg_replace('/[^0-9,\.]/', '', (string)$rawPrice);
        $cleanPrice = str_replace(',', '.', $cleanPrice);
        $newPrice = (float) $cleanPrice;

        if ($newPrice < 0) {
            return response()->json([
                'success' => false,
                'message' => 'O preço deve ser maior ou igual a zero.'
            ], 422);
        }

        $liveBrechoId = 1;
        $live = null;
        if ($liveId) {
            $live = Live::find($liveId);
            $liveBrechoId = $live ? ($live->brecho_id ?: 1) : 1;
        }
        if (!$live) {
            $live = Live::where('ativo', true)->orderByDesc('id')->first();
            if ($live) {
                $liveBrechoId = $live->brecho_id ?: 1;
            }
        }

        $item = null;
        if ($itemId) {
            $item = Item::find($itemId);
        }

        // 1. Tenta buscar por código ou id da peça
        if (!$item && $code) {
            $cleanCode = ltrim($code, '#');
            $cleanCode = trim($cleanCode);

            $item = Item::where(function ($q) use ($liveBrechoId) {
                    $q->where('brecho_id', $liveBrechoId)
                      ->orWhereNull('brecho_id');
                })
                ->where(function ($q) use ($code, $cleanCode) {
                    $q->where('codigo', $code)
                      ->orWhere('codigo', $cleanCode)
                      ->orWhere('codigo', mb_strtoupper($code, 'UTF-8'))
                      ->orWhere('codigo', mb_strtoupper($cleanCode, 'UTF-8'))
                      ->orWhere('codigo', mb_strtolower($code, 'UTF-8'))
                      ->orWhere('codigo', mb_strtolower($cleanCode, 'UTF-8'))
                      ->orWhere('id', is_numeric($code) ? (int)$code : (is_numeric($cleanCode) ? (int)$cleanCode : -1));
                })
                ->first();
        }

        // 2. Tenta buscar por codigo_live vinculado a esta live na tabela live_items
        if (!$item && $liveId && Schema::hasTable('live_items')) {
            $searchTerms = array_unique(array_filter([$codigoLive, $code, $itemId]));
            foreach ($searchTerms as $term) {
                $cleanTerm = ltrim(trim((string)$term), '#');
                $liveItemRow = DB::table('live_items')
                    ->where('live_id', $liveId)
                    ->where(function($q) use ($term, $cleanTerm) {
                        $q->where('codigo_live', $term)
                          ->orWhere('codigo_live', $cleanTerm)
                          ->orWhere('codigo_live', mb_strtolower($term, 'UTF-8'))
                          ->orWhere('codigo_live', mb_strtolower($cleanTerm, 'UTF-8'));
                    })
                    ->first();

                if ($liveItemRow && $liveItemRow->item_id) {
                    $item = Item::find($liveItemRow->item_id);
                    if ($item) break;
                }
            }
        }

        // 3. Busca genérica por ID se o código for puramente numérico
        if (!$item && $code && is_numeric($code)) {
            $item = Item::find((int)$code);
        }

        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => 'Item não encontrado para atualizar o preço.'
            ], 404);
        }

        // 1. Atualiza no cadastro principal do item
        $item->preco = $newPrice;
        $item->save();

        // 2. Se o item estiver em sacolinha de cliente, atualiza o preço na sacolinha imediatamente
        $sacolinhaPrice = $newPrice;
        if ($live && $live->tipo_live === 'precinho') {
            $sacolinhaPrice = round($newPrice * 0.5, 2);
        }

        // Atualiza em todas as sacolinhas ativas (sem preço manual) que contenham esta peça
        $sacolinhasAfetadas = Sacolinhas::withoutGlobalScopes()
            ->where('item_id', $item->id)
            ->where('status', '!=', 'pedido')
            ->where(function ($q) {
                $q->where('preco_manual', false)->orWhereNull('preco_manual');
            })
            ->update([
                'price' => $sacolinhaPrice,
                'updated_at' => now()
            ]);

        // 3. Totais recalculados da Live
        $totalLiveItems = 0;
        $totalLiveValue = 0;
        $totalLiveValueFormatted = 'R$ 0,00';
        if ($liveId) {
            $sacolinhasTotals = Sacolinhas::withoutGlobalScopes()
                ->where('live_id', $liveId)
                ->where('status', '!=', 'pedido')
                ->selectRaw('COUNT(*) as total_itens, COALESCE(SUM(price * quantity), 0) as total_valor')
                ->first();

            $totalLiveItems = (int) ($sacolinhasTotals->total_itens ?? 0);
            $totalLiveValue = (float) ($sacolinhasTotals->total_valor ?? 0);
            $totalLiveValueFormatted = 'R$ ' . number_format($totalLiveValue, 2, ',', '.');
        }

        $isPrecinhoUpdate = ($live && $live->tipo_live === 'precinho');
        $displayPriceUpdate = $isPrecinhoUpdate ? $sacolinhaPrice : $newPrice;

        return response()->json([
            'success' => true,
            'message' => 'Preço atualizado com sucesso para R$ ' . number_format($displayPriceUpdate, 2, ',', '.') . ($isPrecinhoUpdate ? ' (50% OFF aplicado: R$ ' . number_format($displayPriceUpdate, 2, ',', '.') . ')' : '') . '!',
            'data' => [
                'item_id' => $item->id,
                'code' => $item->codigo,
                'price' => $displayPriceUpdate,
                'original_price' => $newPrice,
                'is_precinho' => $isPrecinhoUpdate,
                'formatted_price' => 'R$ ' . number_format($displayPriceUpdate, 2, ',', '.'),
                'total_sacolinhas_itens' => $totalLiveItems,
                'total_valor' => $totalLiveValue,
                'total_valor_formatado' => $totalLiveValueFormatted
            ]
        ]);
    }

    /**
     * Vincula um item da live a um comprador (e opcionalmente a uma mensagem do chat)
     * Suporta inserção direta ('add' - estoque múltiplo) ou transferência ('transfer')
     */
    public function linkItemBuyer(Request $request)
    {
        $request->validate([
            'live_id' => 'required|exists:lives,id',
            'item_id' => 'nullable|exists:items,id',
            'code' => 'nullable|string',
            'username' => 'required|string',
            'buyer_name' => 'nullable|string',
            'user_id' => 'nullable|integer',
            'message_id' => 'nullable|integer',
            'action_mode' => 'nullable|in:add,transfer',
            'transfer_from_user_id' => 'nullable|integer',
            'transfer_from_sacolinha_id' => 'nullable|integer',
            'transfer_from_username' => 'nullable|string'
        ]);

        $liveId = $request->input('live_id');
        $itemId = $request->input('item_id');
        $username = trim((string) $request->input('username'));
        $buyerName = trim((string) $request->input('buyer_name'));
        $userId = $request->input('user_id') ?: null;
        $messageId = $request->input('message_id') ?: null;
        $actionMode = $request->input('action_mode', 'add');
        $transferFromUserId = $request->input('transfer_from_user_id');
        $transferFromSacolinhaId = $request->input('transfer_from_sacolinha_id');
        $transferFromUsername = trim(ltrim((string)$request->input('transfer_from_username'), '@'));
        if (!$transferFromUserId && $transferFromUsername) {
            $fromUser = $this->findUserByUsername($transferFromUsername);
            if ($fromUser) {
                $transferFromUserId = $fromUser->id;
            }
        }
        $liveBrechoId = DB::table('lives')->where('id', $liveId)->value('brecho_id') ?? 1;

        if (!$itemId && $request->filled('code')) {
            $code = trim((string)$request->input('code'));
            $cleanCode = ltrim($code, '#');
            $cleanCode = trim($cleanCode);

            $foundItem = Item::where('brecho_id', $liveBrechoId)
                ->where(function ($q) use ($code, $cleanCode) {
                    $q->where('codigo', $code)
                      ->orWhere('codigo', $cleanCode)
                      ->orWhere('codigo', mb_strtoupper($code, 'UTF-8'))
                      ->orWhere('codigo', mb_strtoupper($cleanCode, 'UTF-8'))
                      ->orWhere('codigo', mb_strtolower($code, 'UTF-8'))
                      ->orWhere('codigo', mb_strtolower($cleanCode, 'UTF-8'))
                      ->orWhere('id', is_numeric($code) ? (int)$code : (is_numeric($cleanCode) ? (int)$cleanCode : -1));
                })
                ->first();
            if ($foundItem) {
                $itemId = $foundItem->id;
            }
        }

        $item = $itemId ? Item::find($itemId) : null;
        if (!$item) {
            return response()->json(['success' => false, 'message' => 'Item não encontrado.'], 404);
        }

        // Se user_id não foi passado, tenta encontrar cliente pelo username cadastrado
        if (!$userId) {
            $cleanUser = trim(ltrim($username, '@'));
            $matchedUser = $this->findUserByUsername($cleanUser);
            if ($matchedUser) {
                $userId = $matchedUser->id;
                if (!$buyerName) {
                    $buyerName = $matchedUser->name;
                }
            } else {
                // Tenta encontrar telefone nas mensagens da live deste usuário para auto-cadastrar
                $phone = $this->findPhoneInUserLiveMessages($liveId, $cleanUser);
                if ($phone) {
                    $detectedPlatform = LiveMessage::where('live_id', $liveId)
                        ->where(function ($q) use ($cleanUser) {
                            $q->where('username', $cleanUser)->orWhere('username', '@' . $cleanUser);
                        })
                        ->orderByDesc('id')
                        ->value('plataforma') ?: 'instagram';
                    $newUser = $this->autoRegisterClientFromLive($cleanUser, $phone, $detectedPlatform, $liveId);
                    if ($newUser) {
                        $userId = $newUser->id;
                        $buyerName = $newUser->name;
                    }
                }
            }
        }

        // 1. Atualizar ou inserir em live_items (mantém registro de que a peça está sendo movimentada na live)
        $updateData = [
            'status_movimentacao' => 'enviado',
            'updated_at' => now()
        ];
        if (Schema::hasColumn('live_items', 'user_id')) {
            $updateData['user_id'] = $userId;
        }
        if (Schema::hasColumn('live_items', 'buyer_username')) {
            $updateData['buyer_username'] = $username;
        }
        if (Schema::hasColumn('live_items', 'buyer_name')) {
            $updateData['buyer_name'] = $buyerName ?: null;
        }
        if (Schema::hasColumn('live_items', 'live_message_id')) {
            $updateData['live_message_id'] = $messageId;
        }

        DB::table('live_items')->updateOrInsert(
            ['live_id' => $liveId, 'item_id' => $itemId],
            $updateData
        );

        // Se o item tiver Short publicado no YouTube, atualiza com status de VENDIDO
        $targetLiveItem = DB::table('live_items')
            ->where('live_id', $liveId)
            ->where('item_id', $itemId)
            ->first();
        if ($targetLiveItem && !empty($targetLiveItem->youtube_video_id) && $targetLiveItem->youtube_status === 'published') {
            $artisan = base_path('artisan');
            exec(sprintf('nohup php %s app:mark-youtube-sold --item_id=%d > /dev/null 2>&1 &', escapeshellarg($artisan), $targetLiveItem->id));
        }

        $live = Live::find($liveId);
        $liveBrechoId = $live ? ($live->brecho_id ?: 1) : 1;
        $price = $item->preco;
        if ($live && $live->tipo_live === 'precinho') {
            $price = $price * 0.5;
        }

        $createdSacolinhaId = null;

        // 2. Colocar o item na Sacolinha da cliente (se tiver cadastro com telefone)
        if ($userId) {
            if ($actionMode === 'transfer') {
                // Modo TRANSFERÊNCIA: transfere a sacolinha anterior para a nova cliente
                $queryTransfer = Sacolinhas::where('item_id', $itemId)
                    ->where('live_id', $liveId)
                    ->where('status', '!=', 'pedido');

                if ($transferFromSacolinhaId) {
                    $queryTransfer->where('id', $transferFromSacolinhaId);
                } elseif ($transferFromUserId) {
                    $queryTransfer->where('user_id', $transferFromUserId);
                }

                $sacolinhaToTransfer = $queryTransfer->first();

                if ($sacolinhaToTransfer) {
                    $sacolinhaToTransfer->update([
                        'user_id' => $userId,
                        'brecho_id' => $liveBrechoId,
                        'price' => $price,
                        'add_at' => now(),
                        'status' => 'live'
                    ]);
                    $createdSacolinhaId = $sacolinhaToTransfer->id;
                } else {
                    $newSac = Sacolinhas::create([
                        'user_id' => $userId,
                        'item_id' => $itemId,
                        'live_id' => $liveId,
                        'brecho_id' => $liveBrechoId,
                        'price' => $price,
                        'add_at' => now(),
                        'quantity' => 1,
                        'status' => 'live'
                    ]);
                    $createdSacolinhaId = $newSac->id;
                }
            } else {
                // Modo ADICIONAR TAMBÉM (Estoque Múltiplo - Melissas etc):
                // Cria ou incrementa sacolinha para este novo usuário sem mexer nas sacolinhas das outras clientes
                $userExistingSac = Sacolinhas::where('item_id', $itemId)
                    ->where('live_id', $liveId)
                    ->where('user_id', $userId)
                    ->where('status', '!=', 'pedido')
                    ->first();

                if ($userExistingSac) {
                    $userExistingSac->update([
                        'quantity' => 1,
                        'price' => $price,
                        'updated_at' => now()
                    ]);
                    $createdSacolinhaId = $userExistingSac->id;
                } else {
                    $newSac = Sacolinhas::create([
                        'user_id' => $userId,
                        'item_id' => $itemId,
                        'live_id' => $liveId,
                        'brecho_id' => $liveBrechoId,
                        'price' => $price,
                        'add_at' => now(),
                        'quantity' => 1,
                        'status' => 'live'
                    ]);
                    $createdSacolinhaId = $newSac->id;
                }
            }

            DB::table('brecho_clientes')->updateOrInsert(
                [
                    'brecho_id' => $liveBrechoId,
                    'user_id' => $userId
                ],
                [
                    'origem' => 'live',
                    'updated_at' => now(),
                ]
            );

            $item->update(['status' => 'sacolinha', 'localizacao' => 'Sacolinha']);
        } else {
            // Sem cadastro com telefone:
            if ($actionMode === 'transfer') {
                if ($transferFromSacolinhaId) {
                    Sacolinhas::where('id', $transferFromSacolinhaId)->delete();
                } elseif ($transferFromUserId) {
                    Sacolinhas::where('item_id', $itemId)->where('live_id', $liveId)->where('user_id', $transferFromUserId)->delete();
                }
            }

            // Se não restar nenhuma sacolinha ativa deste item, mantém status como 'live'
            $hasAnySacolinha = Sacolinhas::where('item_id', $itemId)->where('live_id', $liveId)->where('status', '!=', 'pedido')->exists();
            if (!$hasAnySacolinha) {
                $item->update(['status' => 'live', 'localizacao' => 'Live']);
            }
        }

        // 3. Se houver messageId e a tabela live_messages tiver os campos, atualiza a mensagem
        if ($messageId && Schema::hasTable('live_messages')) {
            $msgUpdate = [];
            if (Schema::hasColumn('live_messages', 'linked_item_id')) {
                $msgUpdate['linked_item_id'] = $itemId;
            }
            if (Schema::hasColumn('live_messages', 'linked_code')) {
                $msgUpdate['linked_code'] = $item->codigo;
            }
            if (!empty($msgUpdate)) {
                DB::table('live_messages')->where('id', $messageId)->update($msgUpdate);
            }
        }

        // Montar a lista atualizada de TODOS os compradores deste item nesta live
        $currentSacolinhas = DB::table('sacolinhas')
            ->join('users', 'sacolinhas.user_id', '=', 'users.id')
            ->where('sacolinhas.live_id', $liveId)
            ->where('sacolinhas.item_id', $itemId)
            ->where('sacolinhas.status', '!=', 'pedido')
            ->select(
                'sacolinhas.id as sacolinha_id',
                'sacolinhas.user_id',
                'sacolinhas.quantity',
                'sacolinhas.price',
                'users.name as buyer_name',
                'users.whatsapp as buyer_whatsapp',
                'users.phone as buyer_phone',
                'users.telefone_principal as buyer_telefone_principal',
                'users.instagram as buyer_instagram',
                'users.tiktok as buyer_tiktok',
                'users.youtube as buyer_youtube'
            )
            ->get();

        $curBuyerHandlesMap = $this->loadSocialHandlesMapForUserIds($currentSacolinhas->pluck('user_id')->all());

        $allBuyers = [];
        $seenBuyerUserIds = [];
        $seenBuyerUsernames = [];

        foreach ($currentSacolinhas as $cs) {
            $p = $cs->buyer_whatsapp ?: ($cs->buyer_phone ?: ($cs->buyer_telefone_principal ?: null));
            $cleanRowUser = mb_strtolower(trim(ltrim($username, '@')), 'UTF-8');
            $cleanIg = !empty($cs->buyer_instagram) ? mb_strtolower(trim(ltrim($cs->buyer_instagram, '@')), 'UTF-8') : null;
            $cleanTt = !empty($cs->buyer_tiktok) ? mb_strtolower(trim(ltrim($cs->buyer_tiktok, '@')), 'UTF-8') : null;
            $cleanYt = !empty($cs->buyer_youtube) ? mb_strtolower(trim(ltrim($cs->buyer_youtube, '@')), 'UTF-8') : null;
            $uHandles = $curBuyerHandlesMap[(int) $cs->user_id] ?? ['all_map' => []];

            $u = null;
            if ($cleanRowUser && isset($uHandles['all_map'][$cleanRowUser])) {
                $u = $uHandles['all_map'][$cleanRowUser];
            } elseif ($cleanRowUser && ($cleanRowUser === $cleanYt)) {
                $u = $cs->buyer_youtube;
            } elseif ($cleanRowUser && ($cleanRowUser === $cleanTt)) {
                $u = $cs->buyer_tiktok;
            } elseif ($cleanRowUser && ($cleanRowUser === $cleanIg)) {
                $u = $cs->buyer_instagram;
            } else {
                $u = $cs->buyer_instagram ?: ($cs->buyer_tiktok ?: ($cs->buyer_youtube ?: ($cs->buyer_name ?: 'cliente')));
            }
            $u = trim(ltrim((string) $u, '@'));

            // Evita duplicar comprador por user_id
            if ($cs->user_id && in_array((int)$cs->user_id, $seenBuyerUserIds, true)) {
                continue;
            }
            if ($cs->user_id) {
                $seenBuyerUserIds[] = (int)$cs->user_id;
            }
            $seenBuyerUsernames[] = mb_strtolower($u, 'UTF-8');
            if ($cleanIg) $seenBuyerUsernames[] = $cleanIg;
            if ($cleanTt) $seenBuyerUsernames[] = $cleanTt;
            if ($cleanYt) $seenBuyerUsernames[] = $cleanYt;
            foreach (array_keys($uHandles['all_map']) as $hNorm) {
                $seenBuyerUsernames[] = $hNorm;
            }

            $allBuyers[] = [
                'sacolinhaId' => $cs->sacolinha_id,
                'userId' => $cs->user_id,
                'username' => $u,
                'displayName' => $cs->buyer_name ?: $u,
                'phone' => $p,
                'hasPhone' => !empty($p),
                'quantity' => (int)$cs->quantity,
                'instagram' => $cleanIg,
                'tiktok' => $cleanTt,
                'youtube' => $cleanYt,
                'handles' => array_keys($uHandles['all_map'])
            ];
        }

        // Se o usuário selecionado ainda não possui telefone (esperando cadastro), garante que apareça na lista de compradores
        if (!$userId && $username) {
            $cleanU = mb_strtolower(trim(ltrim($username, '@')), 'UTF-8');
            $alreadyIncluded = in_array($cleanU, $seenBuyerUsernames, true) || collect($allBuyers)->contains(function($b) use ($cleanU) {
                return mb_strtolower($b['username'], 'UTF-8') === $cleanU
                    || ($b['instagram'] ?? null) === $cleanU
                    || ($b['tiktok'] ?? null) === $cleanU
                    || ($b['youtube'] ?? null) === $cleanU
                    || (!empty($b['handles']) && in_array($cleanU, $b['handles'], true));
            });
            if (!$alreadyIncluded) {
                $allBuyers[] = [
                    'sacolinhaId' => null,
                    'userId' => null,
                    'username' => ltrim($username, '@'),
                    'displayName' => $buyerName ?: ltrim($username, '@'),
                    'phone' => null,
                    'hasPhone' => false,
                    'quantity' => 1
                ];
            }
        }

        $buyerPhone = null;
        if ($userId) {
            $userObj = User::find($userId);
            if ($userObj) {
                $buyerPhone = $userObj->whatsapp ?: ($userObj->phone ?: ($userObj->telefone_principal ?: null));
            }
        }

        // Disparos externos (Severino WhatsApp + Aviso de cadastro no chat da live) em segundo plano para resposta instantânea
        $severinoWhatsappResult = null;
        $outboundChatNotice = null;
        if ((int) $liveBrechoId === 1 && ($userId || (empty($buyerPhone) && !empty($username)))) {
            try {
                \App\Jobs\NotifyLiveItemBuyerJob::dispatch(
                    (int) $liveId,
                    (int) $itemId,
                    (float) $price,
                    $userId ? (int) $userId : null,
                    (string) $username,
                    !empty($buyerPhone),
                    $messageId ? (int) $messageId : null,
                    $targetLiveItem->codigo_live ?? null
                );
                $outboundChatNotice = ['queued' => true];
            } catch (\Throwable $e) {
                Log::warning('Erro ao enfileirar NotifyLiveItemBuyerJob: ' . $e->getMessage());
            }
        }

        // Totais das sacolinhas da live
        $totals = DB::table('sacolinhas')
            ->where('live_id', $liveId)
            ->where('status', '!=', 'pedido')
            ->selectRaw('COUNT(*) as total_itens, COALESCE(SUM(price * quantity), 0) as total_valor')
            ->first();

        $stats = [
            'sacolinhas_itens' => (int)($totals->total_itens ?? 0),
            'sacolinhas_valor' => (float)($totals->total_valor ?? 0)
        ];

        $message = ($userId && $buyerPhone) 
            ? ($actionMode === 'add' ? 'Item inserido também na sacolinha com sucesso!' : 'Item transferido com sucesso!')
            : 'Comprador @' . ltrim($username, '@') . ' anexado à peça. ' . ($userId ? 'Cliente sem telefone cadastrado.' : 'Aguardando telefone no chat para cadastrar cliente e abrir sacolinha.');

        return response()->json([
            'success' => true,
            'message' => $message,
            'severino_whatsapp' => $severinoWhatsappResult,
            'outbound_chat_notice' => $outboundChatNotice,
            'data' => [
                'item_id' => $itemId,
                'live_id' => $liveId,
                'user_id' => $userId,
                'buyer_username' => $username,
                'buyer_name' => $buyerName,
                'buyer_phone' => $buyerPhone,
                'has_phone' => !empty($buyerPhone),
                'message_id' => $messageId,
                'waiting_phone' => empty($buyerPhone),
                'sacolinha_id' => $createdSacolinhaId,
                'buyers' => $allBuyers
            ],
            'stats' => $stats
        ]);
    }

    /**
     * Remove o comprador vinculado a um item da live e remove da sacolinha.
     * Suporta remoção de um comprador específico ou desvinculação completa.
     */
    public function unlinkItemBuyer(Request $request)
    {
        $request->validate([
            'live_id' => 'required|exists:lives,id',
            'item_id' => 'nullable|exists:items,id',
            'code' => 'nullable|string',
            'message_id' => 'nullable|integer',
            'user_id' => 'nullable|integer',
            'username' => 'nullable|string',
            'sacolinha_id' => 'nullable|integer'
        ]);

        $liveId = $request->input('live_id');
        $itemId = $request->input('item_id');
        $messageId = $request->input('message_id');
        $userId = $request->input('user_id');
        $username = $request->input('username');
        $sacolinhaId = $request->input('sacolinha_id');
        $liveBrechoId = DB::table('lives')->where('id', $liveId)->value('brecho_id') ?? 1;

        if (!$itemId && $request->filled('code')) {
            $code = trim((string)$request->input('code'));
            $cleanCode = ltrim($code, '#');
            $cleanCode = trim($cleanCode);

            $item = Item::where('brecho_id', $liveBrechoId)
                ->where(function ($q) use ($code, $cleanCode) {
                    $q->where('codigo', $code)
                      ->orWhere('codigo', $cleanCode)
                      ->orWhere('codigo', mb_strtoupper($code, 'UTF-8'))
                      ->orWhere('codigo', mb_strtoupper($cleanCode, 'UTF-8'))
                      ->orWhere('codigo', mb_strtolower($code, 'UTF-8'))
                      ->orWhere('codigo', mb_strtolower($cleanCode, 'UTF-8'))
                      ->orWhere('id', is_numeric($code) ? (int)$code : (is_numeric($cleanCode) ? (int)$cleanCode : -1));
                })
                ->first();
            if ($item) {
                $itemId = $item->id;
            }
        }

        if (!$itemId && $messageId) {
            $existing = DB::table('live_items')->where('live_id', $liveId)->where('live_message_id', $messageId)->first();
            if ($existing) {
                $itemId = $existing->item_id;
            } elseif (Schema::hasTable('live_messages')) {
                $msgRow = DB::table('live_messages')->where('id', $messageId)->first();
                if ($msgRow && !empty($msgRow->linked_item_id)) {
                    $itemId = $msgRow->linked_item_id;
                }
            }
        }

        // Remover sacolinha
        if ($sacolinhaId) {
            DB::table('sacolinhas')->where('id', $sacolinhaId)->delete();
        } elseif ($userId && $itemId) {
            DB::table('sacolinhas')->where('item_id', $itemId)->where('user_id', $userId)->where('live_id', $liveId)->delete();
        } elseif ($username && $itemId) {
            $matchedUser = $this->findUserByUsername($username);
            if ($matchedUser) {
                DB::table('sacolinhas')->where('item_id', $itemId)->where('user_id', $matchedUser->id)->where('live_id', $liveId)->delete();
            } else {
                DB::table('sacolinhas')->where('item_id', $itemId)->where('live_id', $liveId)->delete();
            }
        } elseif ($itemId) {
            // Se nenhum comprador específico foi informado, desvincula todas as sacolinhas desse item nesta live
            DB::table('sacolinhas')->where('item_id', $itemId)->where('live_id', $liveId)->delete();
        }

        // Verificar compradores restantes deste item nesta live
        $remainingSacolinhas = collect();
        if ($itemId) {
            $remainingSacolinhas = DB::table('sacolinhas')
                ->join('users', 'sacolinhas.user_id', '=', 'users.id')
                ->where('sacolinhas.live_id', $liveId)
                ->where('sacolinhas.item_id', $itemId)
                ->where('sacolinhas.status', '!=', 'pedido')
                ->select(
                    'sacolinhas.id as sacolinha_id',
                    'sacolinhas.user_id',
                    'sacolinhas.quantity',
                    'sacolinhas.price',
                    'users.name as buyer_name',
                    'users.whatsapp as buyer_whatsapp',
                    'users.phone as buyer_phone',
                    'users.telefone_principal as buyer_telefone_principal',
                    'users.instagram as buyer_instagram',
                    'users.tiktok as buyer_tiktok'
                )
                ->get();
        }

        $allRemainingBuyers = [];
        $seenBuyerUserIds = [];
        foreach ($remainingSacolinhas as $rs) {
            if ($rs->user_id && in_array((int)$rs->user_id, $seenBuyerUserIds, true)) {
                continue;
            }
            if ($rs->user_id) {
                $seenBuyerUserIds[] = (int)$rs->user_id;
            }

            $p = $rs->buyer_whatsapp ?: ($rs->buyer_phone ?: ($rs->buyer_telefone_principal ?: null));
            $u = $rs->buyer_instagram ?: ($rs->buyer_tiktok ?: ($rs->buyer_name ?: 'cliente'));
            $allRemainingBuyers[] = [
                'sacolinhaId' => $rs->sacolinha_id,
                'userId' => $rs->user_id,
                'username' => ltrim($u, '@'),
                'displayName' => $rs->buyer_name ?: ltrim($u, '@'),
                'phone' => $p,
                'hasPhone' => !empty($p),
                'quantity' => (int)$rs->quantity
            ];
        }

        if ($itemId && Schema::hasTable('live_items')) {
            $existing = DB::table('live_items')->where('live_id', $liveId)->where('item_id', $itemId)->first();

            if ($remainingSacolinhas->isEmpty()) {
                // Não restam mais sacolinhas ativas para o item: limpa live_items e volta item para 'live'
                $updateData = ['updated_at' => now()];
                if (Schema::hasColumn('live_items', 'user_id')) $updateData['user_id'] = null;
                if (Schema::hasColumn('live_items', 'buyer_username')) $updateData['buyer_username'] = null;
                if (Schema::hasColumn('live_items', 'buyer_name')) $updateData['buyer_name'] = null;
                if (Schema::hasColumn('live_items', 'live_message_id')) $updateData['live_message_id'] = null;

                DB::table('live_items')->where('live_id', $liveId)->where('item_id', $itemId)->update($updateData);
                Item::where('id', $itemId)->update(['status' => 'live', 'localizacao' => 'Live']);
            } else {
                // Ainda existem sacolinhas ativas! Atualiza live_items com os dados do primeiro comprador restante
                $firstRem = $allRemainingBuyers[0];
                $updateData = [
                    'updated_at' => now()
                ];
                if (Schema::hasColumn('live_items', 'user_id')) $updateData['user_id'] = $firstRem['userId'];
                if (Schema::hasColumn('live_items', 'buyer_username')) $updateData['buyer_username'] = $firstRem['username'];
                if (Schema::hasColumn('live_items', 'buyer_name')) $updateData['buyer_name'] = $firstRem['displayName'];

                DB::table('live_items')->where('live_id', $liveId)->where('item_id', $itemId)->update($updateData);
                Item::where('id', $itemId)->update(['status' => 'sacolinha', 'localizacao' => 'Sacolinha']);
            }
        }

        if ($messageId && Schema::hasTable('live_messages')) {
            $msgUpdate = [];
            if (Schema::hasColumn('live_messages', 'linked_item_id')) $msgUpdate['linked_item_id'] = null;
            if (Schema::hasColumn('live_messages', 'linked_code')) $msgUpdate['linked_code'] = null;
            if (!empty($msgUpdate)) {
                DB::table('live_messages')->where('id', $messageId)->update($msgUpdate);
            }
        }

        // Totais das sacolinhas da live
        $totals = DB::table('sacolinhas')
            ->where('live_id', $liveId)
            ->where('status', '!=', 'pedido')
            ->selectRaw('COUNT(*) as total_itens, COALESCE(SUM(price * quantity), 0) as total_valor')
            ->first();

        $stats = [
            'sacolinhas_itens' => (int)($totals->total_itens ?? 0),
            'sacolinhas_valor' => (float)($totals->total_valor ?? 0)
        ];

        return response()->json([
            'success' => true,
            'message' => 'Comprador desvinculado com sucesso.',
            'data' => [
                'remaining_buyers' => $allRemainingBuyers,
                'has_remaining' => count($allRemainingBuyers) > 0
            ],
            'stats' => $stats
        ]);
    }

    /**
     * Inicia o corte de vídeo para a peça atual na live
     */
    public function startVideoCut(Request $request)
    {
        $request->validate([
            'live_id' => 'required|exists:lives,id',
            'item_id' => 'nullable',
            'code' => 'nullable|string',
            'codigo_live' => 'nullable|string'
        ]);

        $liveId = $request->input('live_id');
        $itemId = $request->input('item_id');
        $code = trim((string) $request->input('code'));
        $codigoLive = trim((string) $request->input('codigo_live'));

        if (!$itemId && $code) {
            $item = DB::table('items')->where('codigo', $code)->first();
            if ($item) $itemId = $item->id;
        }

        if (!$itemId && $codigoLive) {
            $liveItem = DB::table('live_items')
                ->where('live_id', $liveId)
                ->whereRaw('LOWER(TRIM(codigo_live)) = ?', [mb_strtolower($codigoLive, 'UTF-8')])
                ->first();
            if ($liveItem) $itemId = $liveItem->item_id;
        }

        if (!$itemId) {
            return response()->json(['success' => false, 'message' => 'Peça não identificada para iniciar o corte.'], 404);
        }

        if (Schema::hasTable('live_items') && Schema::hasColumn('live_items', 'video_cut_status')) {
            DB::table('live_items')->where('live_id', $liveId)->where('item_id', $itemId)->update([
                'video_cut_status' => 'recording',
                'video_cut_started_at' => now(),
                'updated_at' => now()
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Gravação do corte iniciada para a peça #' . ($code ?: $itemId),
            'item_id' => $itemId
        ]);
    }

    /**
     * Finaliza o corte de vídeo no OBS e salva os metadados na tabela live_items
     */
    public function finishVideoCut(Request $request)
    {
        $request->validate([
            'live_id' => 'required|exists:lives,id',
            'item_id' => 'nullable',
            'code' => 'nullable|string',
            'codigo_live' => 'nullable|string',
            'video_path' => 'nullable|string',
            'video_filename' => 'nullable|string',
            'duration' => 'nullable|numeric',
            'trigger' => 'nullable|string'
        ]);

        $liveId = $request->input('live_id');
        $itemId = $request->input('item_id');
        $code = trim((string) $request->input('code'));
        $codigoLive = trim((string) $request->input('codigo_live'));
        $videoPath = $request->input('video_path');
        $videoFilename = $request->input('video_filename');
        if (!$videoFilename && $videoPath) {
            $videoFilename = basename(str_replace('\\', '/', $videoPath));
        }
        $duration = $request->input('duration') !== null ? (int) round($request->input('duration')) : null;
        $trigger = $request->input('trigger', 'voice_ok');

        if (!$itemId && $code) {
            $item = DB::table('items')->where('codigo', $code)->first();
            if ($item) $itemId = $item->id;
        }

        if (!$itemId && $codigoLive) {
            $liveItem = DB::table('live_items')
                ->where('live_id', $liveId)
                ->whereRaw('LOWER(TRIM(codigo_live)) = ?', [mb_strtolower($codigoLive, 'UTF-8')])
                ->first();
            if ($liveItem) $itemId = $liveItem->item_id;
        }

        if (!$itemId && Schema::hasColumn('live_items', 'video_cut_status')) {
            $lastRec = DB::table('live_items')
                ->where('live_id', $liveId)
                ->where('video_cut_status', 'recording')
                ->orderBy('id', 'desc')
                ->first();
            if ($lastRec) $itemId = $lastRec->item_id;
        }

        if (!$itemId) {
            return response()->json(['success' => false, 'message' => 'Peça não identificada para associar o corte.'], 404);
        }

        $updateData = [
            'updated_at' => now()
        ];
        if (Schema::hasColumn('live_items', 'video_cut_status')) {
            $updateData['video_cut_status'] = 'recorded';
        }
        if (Schema::hasColumn('live_items', 'video_cut_path')) {
            $updateData['video_cut_path'] = $videoPath;
        }
        if (Schema::hasColumn('live_items', 'video_cut_filename')) {
            $updateData['video_cut_filename'] = $videoFilename;
        }
        if (Schema::hasColumn('live_items', 'video_cut_duration') && $duration !== null) {
            $updateData['video_cut_duration'] = $duration;
        }
        if (Schema::hasColumn('live_items', 'video_cut_finished_at')) {
            $updateData['video_cut_finished_at'] = now();
        }
        if (Schema::hasColumn('live_items', 'video_cut_trigger')) {
            $updateData['video_cut_trigger'] = $trigger;
        }

        DB::table('live_items')->where('live_id', $liveId)->where('item_id', $itemId)->update($updateData);

        return response()->json([
            'success' => true,
            'message' => 'Corte de vídeo salvo e associado com sucesso à peça!',
            'item_id' => $itemId,
            'video_path' => $videoPath,
            'video_filename' => $videoFilename,
            'duration' => $duration
        ]);
    }

    /**
     * Retorna a lista completa de cortes e status de gravação de todos os itens da live
     */
    public function getVideoCuts(Request $request)
    {
        $liveId = $request->query('live_id');
        if (!$liveId) {
            $activeLive = Live::where('ativo', true)->orderBy('id', 'desc')->first();
            $liveId = $activeLive ? $activeLive->id : null;
        }

        if (!$liveId) {
            return response()->json(['success' => false, 'message' => 'Nenhuma live encontrada.'], 404);
        }

        $hasVideoCutCols = Schema::hasColumn('live_items', 'video_cut_path');
        $hasCodigoLiveCol = Schema::hasColumn('live_items', 'codigo_live');
        $hasBuyerCols = Schema::hasColumn('live_items', 'buyer_username');

        $query = DB::table('live_items')
            ->join('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.live_id', $liveId)
            ->orderBy('live_items.id', 'asc');

        $selects = [
            'live_items.id as live_item_id',
            'live_items.created_at as scanned_at',
            'items.id as item_id',
            'items.codigo',
            'items.nome_do_produto',
            'items.descricao',
            'items.preco'
        ];

        if ($hasCodigoLiveCol) $selects[] = 'live_items.codigo_live';
        if ($hasBuyerCols) {
            $selects[] = 'live_items.buyer_username';
            $selects[] = 'live_items.buyer_name';
        }
        if ($hasVideoCutCols) {
            $selects[] = 'live_items.video_cut_path';
            $selects[] = 'live_items.video_cut_filename';
            $selects[] = 'live_items.video_cut_duration';
            $selects[] = 'live_items.video_cut_status';
            $selects[] = 'live_items.video_cut_started_at';
            $selects[] = 'live_items.video_cut_finished_at';
            $selects[] = 'live_items.video_cut_trigger';
        }

        $items = $query->select($selects)->get()->map(function($row) use ($hasCodigoLiveCol, $hasBuyerCols, $hasVideoCutCols) {
            return [
                'live_item_id' => $row->live_item_id,
                'item_id' => $row->item_id,
                'code' => $row->codigo,
                'live_code' => $hasCodigoLiveCol ? ($row->codigo_live ?? '') : '',
                'buyer_username' => $hasBuyerCols ? ($row->buyer_username ?? null) : null,
                'buyer_name' => $hasBuyerCols ? ($row->buyer_name ?? null) : null,
                'product_name' => $row->nome_do_produto,
                'product_price' => $row->preco,
                'video_cut_path' => $hasVideoCutCols ? ($row->video_cut_path ?? null) : null,
                'video_cut_filename' => $hasVideoCutCols ? ($row->video_cut_filename ?? null) : null,
                'video_cut_duration' => $hasVideoCutCols ? ($row->video_cut_duration ?? null) : null,
                'video_cut_status' => $hasVideoCutCols ? ($row->video_cut_status ?? 'none') : 'none',
                'video_cut_finished_at' => $hasVideoCutCols ? ($row->video_cut_finished_at ?? null) : null,
                'video_cut_trigger' => $hasVideoCutCols ? ($row->video_cut_trigger ?? null) : null
            ];
        });

        $totalItems = $items->count();
        $totalCutsRecorded = $items->filter(fn($i) => $i['video_cut_status'] === 'recorded')->count();
        $totalDurationSec = $items->sum('video_cut_duration');

        return response()->json([
            'success' => true,
            'live_id' => $liveId,
            'total_items' => $totalItems,
            'total_cuts_recorded' => $totalCutsRecorded,
            'total_duration_seconds' => $totalDurationSec,
            'cuts' => $items
        ]);
    }

    /**
     * Retorna a live se estiver ATIVA (ativo = 1) e NÃO ENCERRADA (encerrada_em IS NULL).
     * Garante que mensagens só sejam gravadas enquanto a transmissão estiver efetivamente ao vivo.
     */
    private function getActiveLiveForChat(?int $requestedLiveId = null): ?Live
    {
        if ($requestedLiveId) {
            $live = Live::find($requestedLiveId);
            if ($live && (int)$live->ativo === 1 && is_null($live->encerrada_em)) {
                return $live;
            }
            return null;
        }

        return Live::where('ativo', 1)
            ->whereNull('encerrada_em')
            ->orderBy('id', 'desc')
            ->first();
    }

    /**
     * Detecta textos espúrios de interface (Instagram/TikTok Web) ou scraping acidental de páginas.
     */
    private function isLiveMessageGarbage(string $username, string $message): bool
    {
        $len = mb_strlen($message);
        // Comentários de live dificilmente passam de 300 caracteres; descartar dumps de HTML / documentação
        if ($len < 1 || $len > 300) {
            return true;
        }

        $cleanU = mb_strtolower(trim($username));
        $cleanM = mb_strtolower(trim($message));

        // Nome de usuário idêntico à mensagem (comum em botões lidos como autor e texto)
        if ($cleanU === $cleanM) {
            return true;
        }

        // Se contiver tags HTML
        if (str_contains($message, '<') && str_contains($message, '>')) {
            return true;
        }

        // Termos de interface do Instagram e TikTok que não são comentários reais de compra
        $blacklist = [
            'turbinar reel',
            'patrocinado',
            'áudio original',
            'audio original',
            'carrossel',
            'ver tradução',
            'ver traducao',
            'content posting api',
            'share kit',
            'login kit',
            'docs: support',
            'tiktok minis',
            'tiktok developers',
            'data portability api',
            'bytedance transparency',
            'terms of service',
            'privacy policy',
            'mensagens5mensagens',
            'magiadailhafoodhall',
            'start building today',
            'manage exports',
            'research api',
            'display api',
            'embed videos',
        ];

        foreach ($blacklist as $term) {
            if (str_contains($cleanM, $term) || str_contains($cleanU, $term)) {
                return true;
            }
        }

        // Palavras de botões avulsos capturados por seletores frouxos
        $isolatedButtons = [
            'seguir', 'seguindo', 'trocar', 'remover', 'editar', 'ver mais', 
            'clipe', 'nota...', '•', '...', '…', 'responder', 'reply'
        ];
        if (in_array($cleanM, $isolatedButtons, true) || in_array($cleanU, $isolatedButtons, true)) {
            return true;
        }

        return false;
    }

    /**
     * Recebe mensagens do script do navegador ou extensão
     */
    public function receiveMessage(Request $request)
    {
        if ($request->isMethod('OPTIONS')) {
            return response('', 200)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS, PUT, DELETE')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, X-CSRF-TOKEN, Accept, Origin');
        }

        if (Cache::get('live_capture_paused', false)) {
            return response()->json(['success' => true, 'paused' => true])
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, X-CSRF-TOKEN, Accept, Origin');
        }

        // Extração infalível de payload (JSON string, body bruto, json() ou all())
        $payload = [];
        $raw = $request->getContent();
        if ($raw) {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $decoded = json_decode(stripslashes($raw), true);
            }
            if (!is_array($decoded)) {
                $cleaned = preg_replace('/^["\']|["\']$/', '', trim($raw));
                $decoded = json_decode(stripslashes($cleaned), true);
            }
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }
        if (empty($payload)) {
            $payload = $request->json()->all();
        }
        if (empty($payload)) {
            $payload = $request->all();
        }

        Log::info('[LiveChat receiveMessage]', [
            'raw_length' => strlen($raw ?? ''),
            'raw_preview' => substr($raw ?? '', 0, 100),
            'payload_keys' => array_keys($payload)
        ]);

        $liveIdInput = $payload['live_id'] ?? $request->input('live_id');
        $targetLiveId = ($liveIdInput && is_numeric($liveIdInput) && (int)$liveIdInput > 0) ? (int)$liveIdInput : null;
        $activeLive = $this->getActiveLiveForChat($targetLiveId);

        if (!$activeLive) {
            return response()->json([
                'success' => false,
                'paused' => true,
                'message' => 'Nenhuma live ao vivo no momento. A gravação de chat só ocorre com a live aberta.'
            ], 200)
            ->header('Access-Control-Allow-Origin', '*');
        }

        $liveId = $activeLive->id;

        $plat = strtolower((string) ($payload['platform'] ?? $payload['source'] ?? $payload['provider'] ?? $request->input('platform', 'instagram')));
        if (str_contains($plat, 'tiktok')) {
            $plat = 'tiktok';
        } elseif (str_contains($plat, 'youtube') || str_contains($plat, 'yt')) {
            $plat = 'youtube';
        } else {
            $plat = 'instagram';
        }
        if ($plat === 'instagram' && Cache::get('instagram_capture_stopped', false)) {
            return response()->json(['success' => true, 'stopped' => true])
                ->header('Access-Control-Allow-Origin', '*');
        }
        if ($plat === 'youtube' && Cache::get('youtube_capture_stopped', false)) {
            return response()->json(['success' => true, 'stopped' => true])
                ->header('Access-Control-Allow-Origin', '*');
        }
        if ($plat === 'instagram') {
            Cache::put('insta_capture_active', true, 86400);
        } elseif ($plat === 'youtube') {
            Cache::put('youtube_capture_active', true, 86400);
        }

        // Mapeamento nativo para payloads do Social Stream Ninja e extensões
        $username = $payload['username'] ?? $payload['author'] ?? $payload['chatname'] ?? $request->input('username', '');
        $message = $payload['message'] ?? $payload['chatmessage'] ?? $payload['text'] ?? $request->input('message', '');
        $avatarUrl = $payload['avatar_url'] 
            ?? $payload['profile_picture'] 
            ?? $payload['chatpic'] 
            ?? $payload['chatimg'] 
            ?? $payload['avatar'] 
            ?? $payload['photo'] 
            ?? $request->input('avatar_url', null);

        $cleanUsername = trim((string) $username);
        $messageText = trim((string) $message);

        $hostAccount = trim((string) (
            $payload['host_account']
            ?? $payload['channel']
            ?? $payload['canal']
            ?? $payload['host']
            ?? $payload['streamer']
            ?? $payload['target_account']
            ?? $request->input('host_account', '')
        ));
        if (empty($hostAccount) && !empty($payload['url'])) {
            if (preg_match('/instagram\.com\/([a-zA-Z0-9_\.]+)/i', (string)$payload['url'], $m)) {
                if (!in_array($m[1], ['stories', 'explore', 'direct', 'reels', 'p', 'tv'])) {
                    $hostAccount = $m[1];
                }
            } elseif (preg_match('/tiktok\.com\/@([a-zA-Z0-9_\.]+)/i', (string)$payload['url'], $m)) {
                $hostAccount = $m[1];
            }
        }
        $hostAccount = ltrim($hostAccount, '@');

        if (empty($cleanUsername) || empty($messageText)) {
            return response()->json([
                'success' => false,
                'error' => 'Nome de usuário e mensagem são obrigatórios',
                'debug' => [
                    'raw_received' => $raw,
                    'payload_received' => $payload,
                ]
            ], 422)
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, X-CSRF-TOKEN, Accept, Origin');
        }

        if ($this->isLiveMessageGarbage($cleanUsername, $messageText)) {
            return response()->json([
                'success' => false,
                'ignored' => true,
                'message' => 'Mensagem ignorada por filtro de ruído da interface.'
            ], 200)
            ->header('Access-Control-Allow-Origin', '*');
        }

        $platform = $plat;
        // Persistir avatar permanentemente no disco e recuperar se já existir
        $avatarUrl = $this->persistUserAvatar($cleanUsername, $platform, $avatarUrl);
        $timestamp = $payload['timestamp'] ?? $request->input('timestamp');

        try {
            return DB::transaction(function () use ($liveId, $platform, $cleanUsername, $messageText, $avatarUrl, $timestamp, $hostAccount) {
                // Evitar duplicidade técnica de leitura do DOM (mesmo usuário e texto em menos de 2 segundos)
                $existing = LiveMessage::where('live_id', $liveId)
                    ->where('plataforma', $platform)
                    ->where('username', $cleanUsername)
                    ->where('message', $messageText)
                    ->where('created_at', '>=', now()->subSeconds(2))
                    ->first();
                if ($existing) {
                    if ($avatarUrl && empty($existing->avatar_url)) {
                        $existing->update(['avatar_url' => $avatarUrl]);
                    }
                    if ($hostAccount && empty($existing->host_account)) {
                        $existing->update(['host_account' => $hostAccount]);
                    }
                    return response()->json(['success' => true, 'duplicate' => true, 'data' => $existing]);
                }

                // 1. Salvar a mensagem no chat
                $liveMessage = LiveMessage::create([
                    'live_id' => $liveId,
                    'plataforma' => $platform,
                    'host_account' => $hostAccount ?: null,
                    'username' => $cleanUsername,
                    'message' => $messageText,
                    'avatar_url' => $avatarUrl,
                    'captured_at' => ($timestamp) ? date('Y-m-d H:i:s', strtotime($timestamp)) : now()
                ]);

                // 2. Tentar encontrar usuário correspondente no banco e atualizar photo se necessário
                $user = $this->findUserByUsername($cleanUsername, $platform);
                if ($user && empty($user->photo) && !empty($avatarUrl)) {
                    $safeAvatarKey = preg_replace('/[^a-z0-9._-]/', '_', strtolower($cleanUsername));
                    $filename = "avatars/{$safeAvatarKey}.jpg";
                    if ($safeAvatarKey !== '' && !str_contains($safeAvatarKey, '..') && Storage::disk('public')->exists($filename)) {
                        $user->update(['photo' => $filename]);
                    }
                }

                return response()->json([
                    'success' => true,
                    'message_id' => $liveMessage->id,
                    'matched_user' => $user ? $user->name : null,
                    'matched_codes' => []
                ])
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, X-Requested-With, Authorization, X-CSRF-Token');
            });
        } catch (\Exception $e) {
            Log::error("Erro ao processar mensagem do chat: " . $e->getMessage());
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, X-Requested-With, Authorization, X-CSRF-Token');
        }
    }

    public function receiveMessageBatch(Request $request)
    {
        if ($request->isMethod('OPTIONS')) {
            return response('', 200)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS, PUT, DELETE')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, X-CSRF-TOKEN, Accept, Origin');
        }

        if (Cache::get('live_capture_paused', false)) {
            return response()->json(['success' => true, 'paused' => true])
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, X-CSRF-TOKEN, Accept, Origin');
        }

        $messages = $request->input('messages');
        if (empty($messages)) {
            $messages = $request->json('messages');
        }
        if (empty($messages)) {
            $raw = json_decode($request->getContent(), true);
            if (isset($raw['messages'])) {
                $messages = $raw['messages'];
            } elseif (is_array($raw) && !empty($raw) && isset($raw[0])) {
                $messages = $raw;
            }
        }

        if (!is_array($messages) || empty($messages)) {
            return response()->json(['success' => false, 'message' => 'Lote vazio'])
                ->header('Access-Control-Allow-Origin', '*');
        }

        $liveIdInput = $request->input('live_id');
        $targetLiveId = ($liveIdInput && is_numeric($liveIdInput) && (int)$liveIdInput > 0) ? (int)$liveIdInput : null;
        $activeLive = $this->getActiveLiveForChat($targetLiveId);

        if (!$activeLive) {
            return response()->json([
                'success' => false,
                'paused' => true,
                'message' => 'Nenhuma live ao vivo no momento. Lote ignorado.'
            ], 200)
            ->header('Access-Control-Allow-Origin', '*');
        }

        $liveId = $activeLive->id;

        $createdCount = 0;
        try {
            DB::transaction(function () use ($messages, $liveId, &$createdCount) {
                foreach ($messages as $item) {
                    if (empty($item['username']) || empty($item['message'])) continue;

                    $cleanUsername = trim($item['username']);
                    $messageText = trim($item['message']);
                    if ($this->isLiveMessageGarbage($cleanUsername, $messageText)) continue;
                    $plat = strtolower((string) ($item['platform'] ?? 'instagram'));
                    if (str_contains($plat, 'tiktok')) {
                        $platform = 'tiktok';
                    } elseif (str_contains($plat, 'youtube') || str_contains($plat, 'yt')) {
                        $platform = 'youtube';
                    } else {
                        $platform = 'instagram';
                    }
                    
                    if ($platform === 'instagram') {
                        if (Cache::get('instagram_capture_stopped', false)) continue;
                        Cache::put('insta_capture_active', true, 86400);
                    } elseif ($platform === 'tiktok') {
                        if (Cache::get('tiktok_capture_stopped', false)) continue;
                        Cache::put('tiktok_capture_active', true, 86400);
                    } elseif ($platform === 'youtube') {
                        if (Cache::get('youtube_capture_stopped', false)) continue;
                        Cache::put('youtube_capture_active', true, 86400);
                    }

                    $rawAvatar = $item['avatar_url']
                        ?? $item['profile_picture']
                        ?? $item['chatpic']
                        ?? $item['chatimg']
                        ?? $item['avatar']
                        ?? $item['photo']
                        ?? null;

                    $avatarUrl = $this->persistUserAvatar($cleanUsername, $platform, $rawAvatar);

                    $hostAccount = trim((string) (
                        $item['host_account']
                        ?? $item['channel']
                        ?? $item['canal']
                        ?? $item['host']
                        ?? $item['streamer']
                        ?? $item['target_account']
                        ?? ''
                    ));
                    if (empty($hostAccount) && !empty($item['url'])) {
                        if (preg_match('/instagram\.com\/([a-zA-Z0-9_\.]+)/i', (string)$item['url'], $m)) {
                            if (!in_array($m[1], ['stories', 'explore', 'direct', 'reels', 'p', 'tv'])) {
                                $hostAccount = $m[1];
                            }
                        } elseif (preg_match('/tiktok\.com\/@([a-zA-Z0-9_\.]+)/i', (string)$item['url'], $m)) {
                            $hostAccount = $m[1];
                        }
                    }
                    $hostAccount = ltrim($hostAccount, '@');

                    $existing = LiveMessage::where('live_id', $liveId)
                        ->where('plataforma', $platform)
                        ->where('username', $cleanUsername)
                        ->where('message', $messageText)
                        ->where('created_at', '>=', now()->subSeconds(2))
                        ->first();
                    if ($existing) {
                        if ($avatarUrl && empty($existing->avatar_url)) {
                            $existing->update(['avatar_url' => $avatarUrl]);
                        }
                        if ($hostAccount && empty($existing->host_account)) {
                            $existing->update(['host_account' => $hostAccount]);
                        }
                        continue;
                    }

                    LiveMessage::create([
                        'live_id' => $liveId,
                        'plataforma' => $platform,
                        'host_account' => $hostAccount ?: null,
                        'username' => $cleanUsername,
                        'message' => $messageText,
                        'avatar_url' => $avatarUrl,
                        'captured_at' => now()
                    ]);
                    $createdCount++;
                }
            });
        } catch (\Exception $e) {
            Log::error("Erro no lote do chat: " . $e->getMessage());
        }

        return response()->json(['success' => true, 'processed' => $createdCount])
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->header('Access-Control-Allow-Headers', 'Content-Type, X-Requested-With, Authorization');
    }

    /**
     * Retorna os dados em tempo real para atualização do painel
     */
    /**
     * Incrementa a versão global de cache de clientes/usuários da live para invalidação imediata do delta sync
     */
    protected function bumpLiveUsersCacheVersion(): void
    {
        $cur = (int) Cache::get('live_chat_users_ver', 1);
        Cache::forever('live_chat_users_ver', $cur + 1);
    }

    public function getChatData(Request $request, $liveId)
    {
        // 0. Auto-cadastrar compradores pendentes que informaram o telefone no chat (throttle de 10s para não travar polling)
        if (Cache::add("auto_reg_pending_throttle_{$liveId}", 1, 10)) {
            $this->checkAndAutoRegisterPendingLiveItems($liveId);
        }

        $isDeltaMode = ($request->query('mode') === 'delta');
        $sinceMsgId = $isDeltaMode ? max(0, (int) $request->query('since_msg_id', 0)) : 0;
        $clientItemsSig = $isDeltaMode ? (string) $request->query('items_sig', '') : '';
        $clientOnlineSig = $isDeltaMode ? (string) $request->query('online_sig', '') : '';
        $clientMarkedSig = $isDeltaMode ? (string) $request->query('marked_sig', '') : '';
        $skipCodeRequests = $request->boolean('skip_code_requests', false);

        $limitParam = $request->query('limit', '200');
        $limit = ($limitParam === 'all' || (int)$limitParam >= 5000) ? 5000 : 200;

        // Cachear flags de schema (evita 5+ queries em information_schema a cada 2 segundos)
        $schemaFlags = Cache::remember('live_chat_schema_flags_v1', 3600, function () {
            $hasLiveItems = Schema::hasTable('live_items');
            return [
                'has_live_items' => $hasLiveItems,
                'has_buyer_cols' => $hasLiveItems && Schema::hasColumn('live_items', 'buyer_username'),
                'has_codigo_live' => $hasLiveItems && Schema::hasColumn('live_items', 'codigo_live'),
                'has_video_cut' => $hasLiveItems && Schema::hasColumn('live_items', 'video_cut_path'),
                'has_live_message_id' => $hasLiveItems && Schema::hasColumn('live_items', 'live_message_id'),
            ];
        });

        $liveObj = Live::find($liveId);
        $usersVer = (int) Cache::get('live_chat_users_ver', 1);

        // Polling assíncrono em background (YouTube Chat, YouTube Viewers e Instagram Direct) via sacolinhas_worker
        // Nunca faz chamadas HTTP externas síncronas dentro do getChatData para evitar travamentos de 4s+ no sistema!
        if ($liveObj && (int) $liveObj->ativo === 1 && is_null($liveObj->encerrada_em) && (empty($liveObj->brecho_id) || (int) $liveObj->brecho_id === 1)) {
            if (Cache::add("live_ext_poll_dispatch:{$liveId}", 1, now()->addSeconds(8))) {
                try {
                    \App\Jobs\PollLiveExternalDataJob::dispatch((int) $liveObj->id);
                } catch (\Throwable $ignore) {
                }
            }
        }

        // Totalizadores globais da live inteira + último horário por plataforma em UMA única query
        $platformCountsQuery = LiveMessage::where('live_id', $liveId);
        if ($liveObj && !empty($liveObj->encerrada_em)) {
            $platformCountsQuery->where('created_at', '<=', $liveObj->encerrada_em);
        }
        $platformCounts = $platformCountsQuery
            ->select(
                'plataforma',
                DB::raw('COUNT(*) as total'),
                DB::raw('SUM(CASE WHEN is_marked = 1 THEN 1 ELSE 0 END) as marked'),
                DB::raw('MAX(id) as max_id'),
                DB::raw('MAX(created_at) as last_at')
            )
            ->groupBy('plataforma')
            ->get();

        $totalMessages = (int) $platformCounts->sum('total');
        $instaRow = $platformCounts->firstWhere('plataforma', 'instagram');
        $tiktokRow = $platformCounts->firstWhere('plataforma', 'tiktok');
        $youtubeRow = $platformCounts->firstWhere('plataforma', 'youtube');
        $whatsappRow = $platformCounts->firstWhere('plataforma', 'whatsapp');
        $instaDmRow = $platformCounts->firstWhere('plataforma', 'instagram_dm');
        $totalInsta = (int) ($instaRow->total ?? 0);
        $totalTiktok = (int) ($tiktokRow->total ?? 0);
        $totalYoutube = (int) ($youtubeRow->total ?? 0);
        $totalWhatsapp = (int) ($whatsappRow->total ?? 0);
        $totalInstaDm = (int) ($instaDmRow->total ?? 0);
        $totalMarked = (int) $platformCounts->sum('marked');
        $maxMsgId = (int) ($platformCounts->max('max_id') ?? 0);

        // Assinatura de mensagens marcadas (para sincronizar estrelas em mensagens antigas)
        $markedSumId = 0;
        if ($totalMarked > 0 && $isDeltaMode) {
            $markedSumId = (int) LiveMessage::where('live_id', $liveId)
                ->where('is_marked', 1)
                ->sum('id');
        }
        $currentMarkedSig = "{$totalMarked}:{$markedSumId}";
        $markedIdsDelta = null;
        if ($isDeltaMode && $sinceMsgId > 0 && $clientMarkedSig !== '' && $clientMarkedSig !== $currentMarkedSig) {
            $markedIdsDelta = LiveMessage::where('live_id', $liveId)
                ->where('is_marked', 1)
                ->pluck('id')
                ->values()
                ->toArray();
        }

        // Totalizadores e assinatura de sacolinhas + live_items para delta sync
        $sacolinhasTotals = Sacolinhas::withoutGlobalScopes()
            ->where('live_id', $liveId)
            ->where('status', '!=', 'pedido')
            ->selectRaw('COUNT(*) as total_itens, COALESCE(SUM(price * quantity), 0) as total_valor, COALESCE(MAX(id), 0) as max_id, MAX(updated_at) as max_upd')
            ->first();

        $totalSacolinhasItens = (int) ($sacolinhasTotals->total_itens ?? 0);
        $totalSacolinhasValor = (float) ($sacolinhasTotals->total_valor ?? 0);

        $currentItemsSig = '';
        $itemsUnchanged = false;
        if ($schemaFlags['has_live_items']) {
            $liAgg = DB::table('live_items')
                ->join('items', 'live_items.item_id', '=', 'items.id')
                ->where('live_items.live_id', $liveId)
                ->selectRaw('COUNT(*) as cnt, COALESCE(MAX(live_items.id), 0) as max_id, MAX(live_items.updated_at) as max_li_upd, MAX(items.updated_at) as max_it_upd, COALESCE(SUM(items.preco), 0) as sum_preco')
                ->first();

            $currentItemsSig = md5(json_encode([
                $liAgg->cnt ?? 0,
                $liAgg->max_id ?? 0,
                $liAgg->max_li_upd ?? '',
                $liAgg->max_it_upd ?? '',
                round((float) ($liAgg->sum_preco ?? 0), 2),
                $totalSacolinhasItens,
                round($totalSacolinhasValor, 2),
                $sacolinhasTotals->max_id ?? 0,
                $sacolinhasTotals->max_upd ?? '',
                $usersVer,
                $liveObj?->tipo_live ?? ''
            ]));

            if ($isDeltaMode && $clientItemsSig !== '' && $clientItemsSig === $currentItemsSig) {
                $itemsUnchanged = true;
            }
        }

        $currentOnlineSig = "{$maxMsgId}:{$totalMessages}:{$usersVer}";
        $onlineUnchanged = ($isDeltaMode && $sinceMsgId > 0 && $clientOnlineSig !== '' && $clientOnlineSig === $currentOnlineSig);
        $isIncrementalMsgs = ($isDeltaMode && $sinceMsgId > 0);

        // 1. Mensagens da live (em delta incremental só busca id > since_msg_id)
        if ($isIncrementalMsgs && $maxMsgId <= $sinceMsgId) {
            $rawMessages = collect([]);
        } else {
            $msgQuery = LiveMessage::where('live_id', $liveId);
            if ($liveObj && !empty($liveObj->encerrada_em)) {
                $msgQuery->where('created_at', '<=', $liveObj->encerrada_em);
            }
            if ($isIncrementalMsgs) {
                $rawMessages = $msgQuery
                    ->where('id', '>', $sinceMsgId)
                    ->orderBy('id', 'asc')
                    ->limit(500)
                    ->get();
            } else {
                $rawMessages = $msgQuery
                    ->orderBy('id', 'desc')
                    ->limit($limit)
                    ->get();
            }
        }

        // 2. Pessoas online (pulado quando nada mudou em modo delta)
        $onlineRaw = collect([]);
        $userCounts = collect([]);
        if (!$onlineUnchanged) {
            $userCountsQuery = LiveMessage::where('live_id', $liveId);
            if ($liveObj && !empty($liveObj->encerrada_em)) {
                $userCountsQuery->where('created_at', '<=', $liveObj->encerrada_em);
            }
            $userCounts = $userCountsQuery
                ->select('username', DB::raw('COUNT(*) as total_msgs'), DB::raw('SUM(CASE WHEN is_marked = 1 THEN 1 ELSE 0 END) as marked_msgs'))
                ->groupBy('username')
                ->get()
                ->keyBy('username');

            $onlineQuery = LiveMessage::where('live_id', $liveId);
            if ($liveObj && !empty($liveObj->encerrada_em)) {
                $onlineQuery->where('created_at', '<=', $liveObj->encerrada_em);
            }
            $onlineRaw = $onlineQuery
                ->select('username', 'plataforma', DB::raw('MAX(host_account) as host_account'), DB::raw('MAX(created_at) as last_seen'), DB::raw('MAX(id) as max_id'))
                ->groupBy('username', 'plataforma')
                ->orderByDesc('max_id')
                ->get();
        }

        $allUsernames = $onlineRaw->pluck('username')->merge($rawMessages->pluck('username'))->unique()->filter()->values()->toArray();

        $normalizedLookupSet = [];
        $compactLookupSet = [];
        foreach ($allUsernames as $rawU) {
            $norm = UserSocialHandle::normalizeKey($rawU);
            if ($norm) {
                $normalizedLookupSet[$norm] = true;
            }
            $comp = UserSocialHandle::compactKey($rawU);
            if (mb_strlen($comp, 'UTF-8') >= 4) {
                $compactLookupSet[$comp] = true;
            }
        }
        $normalizedLookupKeys = array_keys($normalizedLookupSet);
        $compactLookupKeys = array_keys($compactLookupSet);

        $matchedBundle = !empty($allUsernames) ? Cache::remember('matched_users_v' . $usersVer . '_' . md5(implode(',', $allUsernames)), 30, function() use ($allUsernames, $normalizedLookupKeys, $compactLookupKeys) {
            $handleRows = collect([]);
            $handleUserIds = [];

            if (User::hasSocialHandlesTable() && (!empty($normalizedLookupKeys) || !empty($compactLookupKeys))) {
                $handleRows = UserSocialHandle::where(function ($q) use ($normalizedLookupKeys, $compactLookupKeys) {
                        if (!empty($normalizedLookupKeys)) {
                            $q->whereIn('username_normalized', $normalizedLookupKeys);
                        }
                        if (!empty($compactLookupKeys)) {
                            $q->orWhereIn('username_compact', $compactLookupKeys);
                        }
                    })
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id')
                    ->get(['user_id', 'plataforma', 'username', 'username_normalized', 'username_compact']);

                $handleUserIds = $handleRows->pluck('user_id')->unique()->values()->all();
            }

            $lookupTerms = array_values(array_unique(array_merge($allUsernames, $normalizedLookupKeys)));
            $users = User::select('id', 'name', 'photo', 'tiktok', 'instagram', 'youtube', 'apelido', 'nome_cliente', 'whatsapp', 'phone')
                ->where(function ($q) use ($lookupTerms, $handleUserIds) {
                    if (!empty($handleUserIds)) {
                        $q->whereIn('id', $handleUserIds);
                    }
                    $q->orWhereIn('tiktok', $lookupTerms)
                      ->orWhereIn('instagram', $lookupTerms)
                      ->orWhereIn('youtube', $lookupTerms)
                      ->orWhereIn('apelido', $lookupTerms)
                      ->orWhereIn('nome_cliente', $lookupTerms)
                      ->orWhereIn('name', $lookupTerms);
                })
                ->get();

            return [
                'users' => $users,
                'handles' => $handleRows,
            ];
        }) : ['users' => collect([]), 'handles' => collect([])];

        $matchedUsersCollection = $matchedBundle['users'] ?? collect([]);
        $matchedHandleRows = $matchedBundle['handles'] ?? collect([]);
        $usersByIdMap = $matchedUsersCollection->keyBy('id');

        // Indexação O(1) de usuários por handles múltiplos + colunas legadas
        $usersByHandlePlatform = [];
        $usersByHandleAny = [];
        $usersByHandleCompactPlatform = [];
        $usersByHandleCompactAny = [];
        foreach ($matchedHandleRows as $hRow) {
            $usr = $usersByIdMap->get($hRow->user_id);
            if (!$usr) {
                continue;
            }
            $plat = UserSocialHandle::normalizePlatform($hRow->plataforma);
            $norm = $hRow->username_normalized ?: UserSocialHandle::normalizeKey($hRow->username);
            $comp = $hRow->username_compact ?: UserSocialHandle::compactKey($hRow->username);
            if ($norm) {
                $pk = "{$plat}:{$norm}";
                if (!isset($usersByHandlePlatform[$pk])) $usersByHandlePlatform[$pk] = $usr;
                if (!isset($usersByHandleAny[$norm])) $usersByHandleAny[$norm] = $usr;
            }
            if (mb_strlen($comp, 'UTF-8') >= 4) {
                $cpk = "{$plat}:{$comp}";
                if (!isset($usersByHandleCompactPlatform[$cpk])) $usersByHandleCompactPlatform[$cpk] = $usr;
                if (!isset($usersByHandleCompactAny[$comp])) $usersByHandleCompactAny[$comp] = $usr;
            }
        }

        $usersByIg = [];
        $usersByTt = [];
        $usersByYt = [];
        $usersByApelido = [];
        $usersByNomeCliente = [];
        $usersByName = [];
        foreach ($matchedUsersCollection as $usr) {
            if (!empty($usr->instagram)) {
                $k = UserSocialHandle::normalizeKey($usr->instagram);
                if ($k && !isset($usersByIg[$k])) $usersByIg[$k] = $usr;
            }
            if (!empty($usr->tiktok)) {
                $k = UserSocialHandle::normalizeKey($usr->tiktok);
                if ($k && !isset($usersByTt[$k])) $usersByTt[$k] = $usr;
            }
            if (!empty($usr->youtube)) {
                $k = UserSocialHandle::normalizeKey($usr->youtube);
                if ($k && !isset($usersByYt[$k])) $usersByYt[$k] = $usr;
            }
            if (!empty($usr->apelido)) {
                $k = UserSocialHandle::normalizeKey($usr->apelido);
                if ($k && !isset($usersByApelido[$k])) $usersByApelido[$k] = $usr;
            }
            if (!empty($usr->nome_cliente)) {
                $k = UserSocialHandle::normalizeKey($usr->nome_cliente);
                if ($k && !isset($usersByNomeCliente[$k])) $usersByNomeCliente[$k] = $usr;
            }
            if (!empty($usr->name)) {
                $k = UserSocialHandle::normalizeKey($usr->name);
                if ($k && !isset($usersByName[$k])) $usersByName[$k] = $usr;
            }
        }

        $resolveUser = function (string $rawUsername, ?string $platform = null) use (
            $usersByHandlePlatform,
            $usersByHandleAny,
            $usersByHandleCompactPlatform,
            $usersByHandleCompactAny,
            $usersByIg,
            $usersByTt,
            $usersByYt,
            $usersByApelido,
            $usersByNomeCliente,
            $usersByName
        ) {
            $uLower = UserSocialHandle::normalizeKey($rawUsername);
            if (!$uLower) {
                return null;
            }
            $comp = UserSocialHandle::compactKey($rawUsername);
            $plat = $platform ? UserSocialHandle::normalizePlatform($platform) : null;

            if ($plat && isset($usersByHandlePlatform["{$plat}:{$uLower}"])) {
                return $usersByHandlePlatform["{$plat}:{$uLower}"];
            }
            if ($plat === 'tiktok' && isset($usersByTt[$uLower])) {
                return $usersByTt[$uLower];
            }
            if ($plat === 'youtube' && isset($usersByYt[$uLower])) {
                return $usersByYt[$uLower];
            }
            if ($plat === 'instagram' && isset($usersByIg[$uLower])) {
                return $usersByIg[$uLower];
            }

            if (isset($usersByHandleAny[$uLower])) {
                return $usersByHandleAny[$uLower];
            }

            if (mb_strlen($comp, 'UTF-8') >= 4) {
                if ($plat && isset($usersByHandleCompactPlatform["{$plat}:{$comp}"])) {
                    return $usersByHandleCompactPlatform["{$plat}:{$comp}"];
                }
                if (isset($usersByHandleCompactAny[$comp])) {
                    return $usersByHandleCompactAny[$comp];
                }
            }

            return $usersByIg[$uLower]
                ?? $usersByYt[$uLower]
                ?? $usersByTt[$uLower]
                ?? $usersByApelido[$uLower]
                ?? $usersByNomeCliente[$uLower]
                ?? $usersByName[$uLower]
                ?? null;
        };

        // Índice em cache dos arquivos avatars/*.jpg em disco (evita 150+ stat/disk checks por polling!)
        $avatarMap = [];
        if (!empty($allUsernames)) {
            $avatarsFromMessages = $rawMessages->whereNotNull('avatar_url')
                ->where('avatar_url', '!=', '')
                ->pluck('avatar_url', 'username')
                ->mapWithKeys(fn($url, $un) => [strtolower(trim($un)) => $url]);

            $diskAvatarsSet = Cache::remember('public_avatars_index_v1', 60, function () {
                $dir = storage_path('app/public/avatars');
                $set = [];
                if (is_dir($dir)) {
                    $files = @scandir($dir);
                    if (is_array($files)) {
                        foreach ($files as $f) {
                            if (str_ends_with($f, '.jpg')) {
                                $set[strtolower(substr($f, 0, -4))] = true;
                            }
                        }
                    }
                }
                return $set;
            });

            foreach ($allUsernames as $u) {
                $uLower = strtolower(trim($u));
                $uMatched = $resolveUser($uLower, null);

                if ($uMatched && !empty($uMatched->photo)) {
                    if (str_starts_with($uMatched->photo, 'http') || str_starts_with($uMatched->photo, '/storage/')) {
                        $avatarMap[$uLower] = $uMatched->photo;
                        continue;
                    }
                    $avatarMap[$uLower] = asset('storage/' . $uMatched->photo);
                    continue;
                }

                if (isset($diskAvatarsSet[$uLower])) {
                    $avatarMap[$uLower] = asset('storage/avatars/' . $uLower . '.jpg');
                    continue;
                }

                if (isset($avatarsFromMessages[$uLower])) {
                    $avatarMap[$uLower] = $avatarsFromMessages[$uLower];
                    continue;
                }

                $cached = Cache::get("avatar_{$uLower}");
                if ($cached) {
                    $avatarMap[$uLower] = $cached;
                    continue;
                }

                $ttCached = Cache::get("tt_avatar_{$uLower}");
                if ($ttCached) {
                    $avatarMap[$uLower] = $ttCached;
                }
            }
        }

        // Mapear itens vinculados por mensagem diretamente da tabela live_items (só quando necessário)
        $linkedByMessage = collect([]);
        $needLinkedByMessage = (!$rawMessages->isEmpty()) || ($isIncrementalMsgs && !$itemsUnchanged);
        if ($needLinkedByMessage && $schemaFlags['has_live_items'] && $schemaFlags['has_live_message_id']) {
            $hasCodigoLiveCol = $schemaFlags['has_codigo_live'];
            $selects = [
                'live_items.live_message_id',
                'items.id as item_id',
                'items.codigo',
                'items.nome_do_produto',
                'items.descricao',
                'items.tamanho',
                'items.cor',
                'items.marca',
                'items.preco'
            ];
            if ($hasCodigoLiveCol) {
                $selects[] = 'live_items.codigo_live';
            }
            $linkedByMessage = DB::table('live_items')
                ->join('items', 'live_items.item_id', '=', 'items.id')
                ->where('live_items.live_id', $liveId)
                ->whereNotNull('live_items.live_message_id')
                ->select($selects)
                ->get()
                ->keyBy('live_message_id');
        }

        // Enriquecer mensagens com avatar, cadastro e peça vinculada (lookup O(1))
        $isPrecinhoGlobal = ($liveObj && $liveObj->tipo_live === 'precinho');
        $mappedMessages = $rawMessages->map(function($msg) use ($avatarMap, $resolveUser, $linkedByMessage, $isPrecinhoGlobal) {
            $uLower = strtolower(trim($msg->username));
            $matchedUser = $resolveUser($uLower, $msg->plataforma);

            $avatar = $avatarMap[$uLower] ?? $msg->avatar_url ?? null;
            if (!$avatar && $matchedUser && !empty($matchedUser->photo)) {
                $avatar = str_starts_with($matchedUser->photo, 'http') || str_starts_with($matchedUser->photo, '/storage/') 
                    ? $matchedUser->photo 
                    : asset('storage/' . $matchedUser->photo);
            }

            $msg->avatar_url = $avatar;
            $msg->user_id = $matchedUser ? $matchedUser->id : null;
            $msg->user_name = $matchedUser ? $matchedUser->name : null;
            $msg->user_apelido = $matchedUser ? $matchedUser->apelido : null;
            $msg->user_whatsapp = $matchedUser ? ($matchedUser->whatsapp ?: $matchedUser->phone) : null;

            if (isset($linkedByMessage[$msg->id])) {
                $li = $linkedByMessage[$msg->id];
                $msg->linked_item_id = $li->item_id;
                $msg->linked_code = $li->codigo;
                $msg->linked_live_code = !empty($li->codigo_live) ? $li->codigo_live : null;
                $msg->linked_product_name = $li->nome_do_produto ?: 'Peça';
                $msg->linked_product_details = $li->descricao ?? '';
                $msg->linked_product_tamanho = $li->tamanho ?? '';
                $msg->linked_product_cor = $li->cor ?? '';
                $linkedPrice = $isPrecinhoGlobal ? round(($li->preco ?? 0) * 0.5, 2) : ($li->preco ?? 0);
                $msg->linked_product_preco = $linkedPrice ? ('R$ ' . number_format($linkedPrice, 2, ',', '.')) : '';
            } else if (!isset($msg->linked_code) || empty($msg->linked_code)) {
                $msg->linked_item_id = null;
                $msg->linked_code = null;
                $msg->linked_live_code = null;
                $msg->linked_product_name = null;
                $msg->linked_product_details = null;
                $msg->linked_product_tamanho = null;
                $msg->linked_product_cor = null;
                $msg->linked_product_preco = null;
            }

            return $msg;
        });

        $messages = $isIncrementalMsgs ? $mappedMessages->values() : $mappedMessages->reverse()->values();
        $markedMessages = $isDeltaMode ? [] : $messages->filter(fn($m) => (bool)$m->is_marked)->values();

        // Mapa enxuto de mensagens vinculadas enviado em delta quando live_items muda
        $linkedByMessageDelta = null;
        if ($isIncrementalMsgs && !$itemsUnchanged) {
            $linkedByMessageDelta = [];
            foreach ($linkedByMessage as $msgIdKey => $li) {
                $linkedPrice = $isPrecinhoGlobal ? round(($li->preco ?? 0) * 0.5, 2) : ($li->preco ?? 0);
                $linkedByMessageDelta[(string) $msgIdKey] = [
                    'linked_item_id' => $li->item_id,
                    'linked_code' => $li->codigo,
                    'linked_live_code' => !empty($li->codigo_live) ? $li->codigo_live : null,
                    'linked_product_name' => $li->nome_do_produto ?: 'Peça',
                    'linked_product_details' => $li->descricao ?? '',
                    'linked_product_tamanho' => $li->tamanho ?? '',
                    'linked_product_cor' => $li->cor ?? '',
                    'linked_product_preco' => $linkedPrice ? ('R$ ' . number_format($linkedPrice, 2, ',', '.')) : '',
                ];
            }
        }

        $onlineUsers = [];
        if (!$onlineUnchanged) {
            foreach ($onlineRaw as $online) {
                $cleanUsername = trim($online->username);
                $uLower = strtolower($cleanUsername);
                $matchedUser = $resolveUser($uLower, $online->plataforma);

                $userAvatar = $avatarMap[$uLower] ?? null;
                if (!$userAvatar && $matchedUser && !empty($matchedUser->photo)) {
                    $userAvatar = str_starts_with($matchedUser->photo, 'http') || str_starts_with($matchedUser->photo, '/storage/') 
                        ? $matchedUser->photo 
                        : asset('storage/' . $matchedUser->photo);
                }

                $onlineUsers[] = [
                    'username' => $cleanUsername,
                    'plataforma' => $online->plataforma,
                    'host_account' => $online->host_account ?: null,
                    'last_seen' => $online->last_seen ? date('H:i:s', strtotime($online->last_seen)) : '',
                    'max_id' => $online->max_id,
                    'avatar_url' => $userAvatar,
                    'user_id' => $matchedUser ? $matchedUser->id : null,
                    'user_name' => $matchedUser ? $matchedUser->name : null,
                    'user_apelido' => $matchedUser ? $matchedUser->apelido : null,
                    'user_whatsapp' => $matchedUser ? ($matchedUser->whatsapp ?: $matchedUser->phone) : null,
                    'total_msgs' => (int) ($userCounts[$cleanUsername]->total_msgs ?? 0),
                    'marked_msgs' => (int) ($userCounts[$cleanUsername]->marked_msgs ?? 0),
                ];
            }

            usort($onlineUsers, function($a, $b) {
                return $b['max_id'] <=> $a['max_id'];
            });
        }

        // 3. Fila de códigos solicitados (pulado quando chat_feed passa skip_code_requests=1)
        $groupedRequests = [];
        if (!$skipCodeRequests) {
            $codeRequests = LiveCodeRequest::with(['user', 'item'])
                ->where('live_id', $liveId)
                ->where('status', 'pending')
                ->orderBy('created_at', 'asc')
                ->get();

            foreach ($codeRequests as $req) {
                if (!$req->item) continue;
                if (!isset($groupedRequests[$req->codigo])) {
                    $groupedRequests[$req->codigo] = [
                        'codigo' => $req->codigo,
                        'item_id' => $req->item_id,
                        'item_nome' => $req->item->nome_do_produto,
                        'item_preco' => $isPrecinhoGlobal ? round(($req->item->preco ?? 0) * 0.5, 2) : $req->item->preco,
                        'item_status' => $req->item->status,
                        'queue' => []
                    ];
                }
                $groupedRequests[$req->codigo]['queue'][] = [
                    'id' => $req->id,
                    'username' => $req->username,
                    'user_id' => $req->user_id,
                    'user_name' => $req->user ? $req->user->name : null,
                    'user_apelido' => $req->user ? $req->user->apelido : null,
                    'message_text' => $req->message_text,
                    'created_at' => $req->created_at->timezone('America/Sao_Paulo')->format('H:i:s')
                ];
            }

            $groupedRequests = array_values($groupedRequests);
        }

        $totalRegisteredOnline = $onlineUnchanged ? null : count(array_filter($onlineUsers, fn($u) => !empty($u['user_id'])));
        $totalRegisteredRecent = $isIncrementalMsgs ? null : $messages->filter(fn($m) => !empty($m->user_id))->count();

        $tiktokActive = Cache::get('tiktok_capture_active', true) && !Cache::get('tiktok_capture_stopped', false);

        // 6. Lista atualizada de live_items (pulada em delta quando assinatura não mudou!)
        $liveItems = [];
        if ($schemaFlags['has_live_items'] && !$itemsUnchanged) {
            $hasBuyerCols = $schemaFlags['has_buyer_cols'];
            $hasCodigoLiveCol = $schemaFlags['has_codigo_live'];
            $hasVideoCutCols = $schemaFlags['has_video_cut'];

            $selects = [
                'live_items.id as live_item_id',
                'live_items.item_id',
                'live_items.created_at as linked_at',
                'items.codigo as code',
                'items.nome_do_produto as productName',
                'items.descricao as productDetails',
                'items.tamanho',
                'items.marca',
                'items.cor',
                'items.preco'
            ];
            if ($hasCodigoLiveCol) {
                $selects[] = 'live_items.codigo_live';
            }
            if ($hasBuyerCols) {
                $selects[] = 'live_items.user_id as buyer_user_id';
                $selects[] = 'live_items.buyer_username';
                $selects[] = 'live_items.buyer_name';
                $selects[] = 'live_items.live_message_id';
                $selects[] = 'users.phone as buyer_phone';
                $selects[] = 'users.whatsapp as buyer_whatsapp';
                $selects[] = 'users.telefone_principal as buyer_telefone_principal';
            }
            if ($hasVideoCutCols) {
                $selects[] = 'live_items.video_cut_path';
                $selects[] = 'live_items.video_cut_filename';
                $selects[] = 'live_items.video_cut_duration';
                $selects[] = 'live_items.video_cut_status';
                $selects[] = 'live_items.video_cut_started_at';
                $selects[] = 'live_items.video_cut_finished_at';
                $selects[] = 'live_items.video_cut_trigger';
            }

            $liveSacolinhas = DB::table('sacolinhas')
                ->join('users', 'sacolinhas.user_id', '=', 'users.id')
                ->where('sacolinhas.live_id', $liveId)
                ->where('sacolinhas.status', '!=', 'pedido')
                ->select(
                    'sacolinhas.id as sacolinha_id',
                    'sacolinhas.item_id',
                    'sacolinhas.user_id',
                    'sacolinhas.quantity',
                    'sacolinhas.price',
                    'users.name as buyer_name',
                    'users.whatsapp as buyer_whatsapp',
                    'users.phone as buyer_phone',
                    'users.telefone_principal as buyer_telefone_principal',
                    'users.instagram as buyer_instagram',
                    'users.tiktok as buyer_tiktok',
                    'users.youtube as buyer_youtube'
                )
                ->get()
                ->groupBy('item_id');

            $chatBuyerHandlesMap = $this->loadSocialHandlesMapForUserIds(
                $liveSacolinhas->flatten(1)->pluck('user_id')->filter()->unique()->values()->all()
            );

            $rawLiveItemsRows = DB::table('live_items')
                ->join('items', 'live_items.item_id', '=', 'items.id')
                ->leftJoin('users', 'live_items.user_id', '=', 'users.id')
                ->where('live_items.live_id', $liveId)
                ->orderBy('live_items.id', 'asc')
                ->select($selects)
                ->get();

            $appearancesMap = $this->getItemLiveAppearancesMap($rawLiveItemsRows->pluck('item_id')->all(), (int) $liveId);

            $liveItems = $rawLiveItemsRows->map(function($row) use ($liveSacolinhas, $chatBuyerHandlesMap, $hasBuyerCols, $isPrecinhoGlobal, $appearancesMap) {
                    $displayPrice = $isPrecinhoGlobal ? round(($row->preco ?? 0) * 0.5, 2) : ($row->preco ?? 0);
                    $row->productPrice = 'R$ ' . number_format($displayPrice, 2, ',', '.');
                    $row->originalPrice = $row->preco;
                    $row->preco = $displayPrice;
                    $row->isPrecinho = $isPrecinhoGlobal;
                    $row->liveAppearancesCount = max(1, (int) ($appearancesMap[$row->item_id] ?? 1));
                    $row->time = $row->linked_at ? date('H:i:s', strtotime($row->linked_at)) : '';
                    
                    $itemSacolinhas = $liveSacolinhas->get($row->item_id, collect());
                    $buyersList = [];
                    $seenBuyerUserIds = [];
                    $seenBuyerUsernames = [];

                    $cleanRowUser = ($hasBuyerCols && !empty($row->buyer_username)) ? mb_strtolower(trim(ltrim($row->buyer_username, '@')), 'UTF-8') : null;

                    foreach ($itemSacolinhas as $sac) {
                        $p = $sac->buyer_whatsapp ?: ($sac->buyer_phone ?: ($sac->buyer_telefone_principal ?: null));
                        $cleanIg = !empty($sac->buyer_instagram) ? mb_strtolower(trim(ltrim($sac->buyer_instagram, '@')), 'UTF-8') : null;
                        $cleanTt = !empty($sac->buyer_tiktok) ? mb_strtolower(trim(ltrim($sac->buyer_tiktok, '@')), 'UTF-8') : null;
                        $cleanYt = !empty($sac->buyer_youtube) ? mb_strtolower(trim(ltrim($sac->buyer_youtube, '@')), 'UTF-8') : null;
                        $uHandles = $chatBuyerHandlesMap[(int) $sac->user_id] ?? ['all_map' => []];

                        if ($cleanRowUser && isset($uHandles['all_map'][$cleanRowUser])) {
                            $u = $uHandles['all_map'][$cleanRowUser];
                        } elseif ($cleanRowUser && ($cleanRowUser === $cleanYt)) {
                            $u = $sac->buyer_youtube;
                        } elseif ($cleanRowUser && ($cleanRowUser === $cleanTt)) {
                            $u = $sac->buyer_tiktok;
                        } elseif ($cleanRowUser && ($cleanRowUser === $cleanIg)) {
                            $u = $sac->buyer_instagram;
                        } else {
                            $u = $sac->buyer_instagram ?: ($sac->buyer_tiktok ?: ($sac->buyer_youtube ?: ($sac->buyer_name ?: 'cliente')));
                        }
                        $u = trim(ltrim((string) $u, '@'));
                        $uLow = mb_strtolower($u, 'UTF-8');

                        if ($sac->user_id && isset($seenBuyerUserIds[(int)$sac->user_id])) {
                            continue;
                        }
                        if ($sac->user_id) {
                            $seenBuyerUserIds[(int)$sac->user_id] = true;
                        }
                        $seenBuyerUsernames[$uLow] = true;
                        if ($cleanIg) $seenBuyerUsernames[$cleanIg] = true;
                        if ($cleanTt) $seenBuyerUsernames[$cleanTt] = true;
                        if ($cleanYt) $seenBuyerUsernames[$cleanYt] = true;
                        foreach (array_keys($uHandles['all_map']) as $hNorm) {
                            $seenBuyerUsernames[$hNorm] = true;
                        }

                        $buyersList[] = [
                            'sacolinhaId' => $sac->sacolinha_id,
                            'userId' => $sac->user_id,
                            'username' => $u,
                            'displayName' => $sac->buyer_name ?: $u,
                            'phone' => $p,
                            'hasPhone' => !empty($p),
                            'quantity' => (int)($sac->quantity ?? 1),
                            'liveMessageId' => null,
                            'instagram' => $cleanIg,
                            'tiktok' => $cleanTt,
                            'youtube' => $cleanYt,
                            'handles' => array_keys($uHandles['all_map'])
                        ];
                    }

                    if ($cleanRowUser) {
                        $rowBuyerUserId = $row->buyer_user_id ? (int)$row->buyer_user_id : null;
                        $alreadyInList = ($rowBuyerUserId && isset($seenBuyerUserIds[$rowBuyerUserId]))
                            || isset($seenBuyerUsernames[$cleanRowUser]);

                        if (!$alreadyInList) {
                            $bPhone = $row->buyer_whatsapp ?: ($row->buyer_phone ?: ($row->buyer_telefone_principal ?: null));
                            $buyersList[] = [
                                'sacolinhaId' => null,
                                'userId' => $row->buyer_user_id,
                                'username' => ltrim($row->buyer_username, '@'),
                                'displayName' => $row->buyer_name ?: ltrim($row->buyer_username, '@'),
                                'phone' => $bPhone,
                                'hasPhone' => !empty($bPhone),
                                'quantity' => 1,
                                'liveMessageId' => $row->live_message_id ?? null
                            ];
                        }
                    }

                    $primaryBuyer = !empty($buyersList) ? $buyersList[0] : null;
                    $row->buyers = $buyersList;
                    $row->buyer_username = $primaryBuyer ? $primaryBuyer['username'] : null;
                    $row->buyer_name = $primaryBuyer ? $primaryBuyer['displayName'] : null;
                    $row->buyer_user_id = $primaryBuyer ? $primaryBuyer['userId'] : null;
                    $row->buyer_phone = $primaryBuyer ? $primaryBuyer['phone'] : null;
                    $row->has_phone = $primaryBuyer ? $primaryBuyer['hasPhone'] : false;

                    return $row;
                });
        }

        $lastInstaAt = !empty($instaRow?->last_at) ? \Carbon\Carbon::parse($instaRow->last_at) : null;
        $lastTiktokAt = !empty($tiktokRow?->last_at) ? \Carbon\Carbon::parse($tiktokRow->last_at) : null;
        $lastYoutubeAt = !empty($youtubeRow?->last_at) ? \Carbon\Carbon::parse($youtubeRow->last_at) : null;

        $instaStopped = Cache::get('instagram_capture_stopped', false);
        $tiktokStopped = Cache::get('tiktok_capture_stopped', false);
        $youtubeStopped = Cache::get('youtube_capture_stopped', false);
        $isPaused = Cache::get('live_capture_paused', false);
        $isLiveActive = (bool)($liveObj && (int)$liveObj->ativo === 1 && is_null($liveObj->encerrada_em));

        $instaActive = $isLiveActive && !$isPaused && !$instaStopped && (Cache::get('insta_capture_active', true) || ($lastInstaAt && now()->diffInSeconds($lastInstaAt) < 300));
        $tiktokActive = $isLiveActive && !$isPaused && !$tiktokStopped && (Cache::get('tiktok_capture_active', true) || ($lastTiktokAt && now()->diffInSeconds($lastTiktokAt) < 300));
        $youtubeActive = $isLiveActive && !$isPaused && !$youtubeStopped && (Cache::get('youtube_capture_active', false) || ($lastYoutubeAt && now()->diffInSeconds($lastYoutubeAt) < 300));

        $totalItensBipados = isset($liAgg) ? (int) ($liAgg->cnt ?? 0) : 0;
        $taxaConversao = $totalItensBipados > 0 ? round(($totalSacolinhasItens / $totalItensBipados) * 100, 1) : null;
        $durationMetrics = $this->computeLiveDurationAndRate($liveObj, $totalSacolinhasValor);
        $viewersSnapshot = $this->getLiveViewersSnapshot($liveObj, $isLiveActive, (bool) $youtubeStopped);

        $responsePayload = [
            'success' => true,
            'delta_mode' => $isDeltaMode,
            'is_incremental_msgs' => $isIncrementalMsgs,
            'max_msg_id' => $maxMsgId,
            'items_sig' => $currentItemsSig,
            'items_unchanged' => $itemsUnchanged,
            'online_sig' => $currentOnlineSig,
            'online_unchanged' => $onlineUnchanged,
            'marked_sig' => $currentMarkedSig,
            'is_live_active' => $isLiveActive,
            'is_paused' => $isPaused,
            'insta_active' => $instaActive,
            'tiktok_active' => $tiktokActive,
            'youtube_active' => $youtubeActive,
            'youtube_stopped' => (bool)$youtubeStopped,
            'last_insta_msg_at' => $lastInstaAt ? $lastInstaAt->format('H:i:s') : null,
            'last_tiktok_msg_at' => $lastTiktokAt ? $lastTiktokAt->format('H:i:s') : null,
            'last_youtube_msg_at' => $lastYoutubeAt ? $lastYoutubeAt->format('H:i:s') : null,
            'last_insta_msg_sec_ago' => $lastInstaAt ? now()->diffInSeconds($lastInstaAt) : null,
            'last_tiktok_msg_sec_ago' => $lastTiktokAt ? now()->diffInSeconds($lastTiktokAt) : null,
            'last_youtube_msg_sec_ago' => $lastYoutubeAt ? now()->diffInSeconds($lastYoutubeAt) : null,
            'youtube_likes' => $liveObj ? Cache::get("live_youtube_likes:{$liveObj->id}") : null,
            'viewers' => $viewersSnapshot,
            'live' => $liveObj ? [
                'id' => $liveObj->id,
                'ativo' => (bool)$liveObj->ativo,
                'tipo_live' => $liveObj->tipo_live,
                'tipo_live_formatado' => $liveObj->tipo_live_formatado,
                'created_at_iso' => $durationMetrics['started_at_iso'],
                'encerrada_em' => $liveObj->encerrada_em ? $liveObj->encerrada_em->format('d/m/Y H:i') : null,
                'encerrada_em_iso' => $durationMetrics['ended_at_iso'],
            ] : null,
            'messages' => $messages,
            'marked_messages' => $markedMessages,
            'code_requests' => $groupedRequests,
            'stats' => [
                'total_messages' => $totalMessages,
                'total_instagram' => $totalInsta,
                'total_tiktok' => $totalTiktok,
                'total_youtube' => $totalYoutube,
                'total_whatsapp' => $totalWhatsapp,
                'total_instagram_dm' => $totalInstaDm,
                'total_marked' => $totalMarked,
                'total_registered' => $totalRegisteredRecent,
                'total_online' => $onlineUnchanged ? null : count($onlineUsers),
                'total_registered_online' => $totalRegisteredOnline,
                'sacolinhas_itens' => $totalSacolinhasItens,
                'sacolinhas_valor' => $totalSacolinhasValor,
                'itens_bipados' => $totalItensBipados,
                'taxa_conversao' => $taxaConversao,
                'duracao_minutos' => $durationMetrics['duracao_minutos'],
                'duracao_formatada' => $durationMetrics['duracao_formatada'],
                'preco_hora' => $durationMetrics['preco_hora'],
            ]
        ];

        if (!$onlineUnchanged) {
            $responsePayload['online_users'] = $onlineUsers;
        }
        if (!$itemsUnchanged) {
            $responsePayload['live_items'] = $liveItems;
        }
        if ($markedIdsDelta !== null) {
            $responsePayload['marked_ids'] = $markedIdsDelta;
        }
        if ($linkedByMessageDelta !== null) {
            $responsePayload['linked_by_message'] = $linkedByMessageDelta;
        }

        return response()->json($responsePayload);
    }

    /**
     * Recebe contagem de espectadores online em tempo real (Instagram, TikTok ou YouTube)
     * enviada pela extensão Chrome ou pelos serviços Node (tiktok-service / insta-service).
     */
    public function receiveViewerCount(Request $request)
    {
        if ($request->isMethod('options')) {
            return response('', 200)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With, Accept, Origin');
        }

        $raw = $request->getContent();
        $payload = [];
        if (!empty($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }
        if (empty($payload)) {
            $payload = $request->all();
        }

        $liveIdInput = $payload['live_id'] ?? $request->input('live_id');
        $targetLiveId = ($liveIdInput && is_numeric($liveIdInput) && (int) $liveIdInput > 0) ? (int) $liveIdInput : null;
        $activeLive = $this->getActiveLiveForChat($targetLiveId);

        if (!$activeLive) {
            return response()->json(['success' => false, 'paused' => true], 200)
                ->header('Access-Control-Allow-Origin', '*');
        }

        $platRaw = strtolower(trim((string) ($payload['platform'] ?? $payload['source'] ?? '')));
        if (str_contains($platRaw, 'tiktok')) {
            $plat = 'tiktok';
        } elseif (str_contains($platRaw, 'youtube') || str_contains($platRaw, 'yt')) {
            $plat = 'youtube';
        } elseif (str_contains($platRaw, 'insta')) {
            $plat = 'instagram';
        } else {
            return response()->json(['success' => false, 'error' => 'Plataforma inválida'], 422)
                ->header('Access-Control-Allow-Origin', '*');
        }

        $rawCount = $payload['count'] ?? $payload['viewers'] ?? $payload['viewer_count'] ?? null;
        if ($rawCount === null || !is_numeric($rawCount)) {
            return response()->json(['success' => false, 'error' => 'Contagem inválida'], 422)
                ->header('Access-Control-Allow-Origin', '*');
        }

        $count = max(0, (int) $rawCount);
        $source = substr(trim((string) ($payload['origin'] ?? $payload['source_type'] ?? 'client')), 0, 40);
        $this->storeLiveViewerCount((int) $activeLive->id, $plat, $count, $source);

        return response()->json([
            'success'  => true,
            'live_id'  => (int) $activeLive->id,
            'platform' => $plat,
            'count'    => $count,
        ], 200)->header('Access-Control-Allow-Origin', '*');
    }

    /**
     * Persiste a contagem atual e o pico de espectadores de uma plataforma no cache da live.
     */
    public function storeLiveViewerCount(int $liveId, string $platform, int $count, string $source = 'client'): void
    {
        $key = "live_viewers:{$liveId}:{$platform}";
        Cache::put($key, [
            'count'      => $count,
            'updated_at' => now()->timestamp,
            'source'     => $source,
        ], now()->addMinutes(10));

        $peakKey = "live_viewers_peak:{$liveId}:{$platform}";
        $prevPeak = (int) Cache::get($peakKey, 0);
        if ($count > $prevPeak) {
            Cache::put($peakKey, $count, now()->addHours(18));
        }
    }

    /**
     * Retorna o snapshot atual de espectadores simultâneos (Instagram, TikTok, YouTube e Total),
     * atualizando o YouTube automaticamente via YouTube Data API v3 (throttle 20s, 1 unidade de cota).
     */
    protected function getLiveViewersSnapshot($liveObj, bool $isLiveActive, bool $youtubeStopped): array
    {
        $empty = [
            'instagram' => null,
            'tiktok'    => null,
            'youtube'   => null,
            'total'     => null,
            'peaks'     => [
                'instagram' => 0,
                'tiktok'    => 0,
                'youtube'   => 0,
            ],
        ];

        if (!$liveObj) {
            return $empty;
        }

        $liveId = (int) $liveObj->id;

        // Leitura 100% em cache (< 1ms) — YouTube é atualizado em segundo plano pelo PollLiveExternalDataJob
        $nowTs = now()->timestamp;
        $staleAfterSec = 120; // Considera ao vivo se atualizado nos últimos 2 minutos
        $platforms = ['instagram', 'tiktok', 'youtube'];
        $counts = [];
        $peaks = [];
        $hasAny = false;
        $sum = 0;

        foreach ($platforms as $p) {
            $peaks[$p] = (int) Cache::get("live_viewers_peak:{$liveId}:{$p}", 0);
            if (!$isLiveActive) {
                $counts[$p] = null;
                continue;
            }
            $entry = Cache::get("live_viewers:{$liveId}:{$p}");
            if (is_array($entry) && isset($entry['count'], $entry['updated_at']) && ($nowTs - (int) $entry['updated_at']) <= $staleAfterSec) {
                $val = max(0, (int) $entry['count']);
                $counts[$p] = $val;
                $sum += $val;
                $hasAny = true;
            } else {
                $counts[$p] = null;
            }
        }

        return [
            'instagram' => $counts['instagram'],
            'tiktok'    => $counts['tiktok'],
            'youtube'   => $counts['youtube'],
            'total'     => $hasAny ? $sum : null,
            'peaks'     => $peaks,
        ];
    }

    /**
     * Salva ou recupera o avatar permanentemente no disco local e vincula ao cliente
     */
    public function persistUserAvatar($username, $platform = 'instagram', $avatarUrl = null, $userId = null)
    {
        $cleanUsername = trim($username);
        if (empty($cleanUsername)) return null;

        $uLower = strtolower($cleanUsername);
        $safeAvatarKey = preg_replace('/[^a-z0-9._-]/', '_', $uLower);
        $safeAvatarKey = ($safeAvatarKey !== '' && !str_contains($safeAvatarKey, '..')) ? $safeAvatarKey : md5($uLower);
        $filename = "avatars/{$safeAvatarKey}.jpg";

        // 1. Se já recebemos um avatarUrl novo nesta requisição
        if (!empty($avatarUrl)) {
            // Se for Base64 (data:image)
            if (str_starts_with($avatarUrl, 'data:image')) {
                try {
                    $data = substr($avatarUrl, strpos($avatarUrl, ',') + 1);
                    $decoded = base64_decode($data);
                    if ($decoded !== false && strlen($decoded) > 100) {
                        Storage::disk('public')->put($filename, $decoded);
                        Cache::forget('public_avatars_index_v1');
                        $localUrl = asset('storage/' . $filename);
                        Cache::forever("avatar_{$uLower}", $localUrl);
                        $this->linkAvatarToUserRecord($cleanUsername, $platform, $filename, $userId);
                        return $localUrl;
                    }
                } catch (\Exception $e) {}
            }

            // Se for URL remota (Instagram CDN, TikTok CDN, etc.), retorna direto sem travar o servidor com download síncrono
            if (str_starts_with($avatarUrl, 'http://') || str_starts_with($avatarUrl, 'https://')) {
                return $avatarUrl;
            }
        }

        // 2. Se não veio avatar na mensagem, buscar nas fontes permanentes:
        // A) Se o arquivo local já existe no disco
        if (Storage::disk('public')->exists($filename)) {
            $localUrl = asset('storage/' . $filename);
            Cache::forever("avatar_{$uLower}", $localUrl);
            $this->linkAvatarToUserRecord($cleanUsername, $platform, $filename, $userId);
            return $localUrl;
        }

        // B) Se o usuário associado tem foto no cadastro
        $user = $userId ? User::find($userId) : $this->findUserByUsername($cleanUsername, $platform);
        if ($user && !empty($user->photo)) {
            if (str_starts_with($user->photo, 'http') || str_starts_with($user->photo, '/storage/')) {
                return $user->photo;
            }
            return asset('storage/' . $user->photo);
        }

        // C) Cache
        $cached = Cache::get("avatar_{$uLower}");
        if ($cached) return $cached;

        // D) Fallback TikTok scraping cache
        if ($platform === 'tiktok') {
            $ttCached = Cache::get("tt_avatar_{$uLower}");
            if ($ttCached) return $ttCached;
        }

        return null;
    }

    protected function linkAvatarToUserRecord($username, $platform, $photoPath, $userId = null)
    {
        try {
            $user = $userId ? User::find($userId) : $this->findUserByUsername($username, $platform);
            if ($user && (empty($user->photo) || str_contains($user->photo, 'placeholder'))) {
                $user->update(['photo' => $photoPath]);
            }
        } catch (\Exception $e) {}
    }

    protected function findUserByUsername($username, $platform = 'instagram')
    {
        $clean = UserSocialHandle::normalizeUsername($username);
        if (empty($clean)) return null;

        $uLower = UserSocialHandle::normalizeKey($clean);
        $compact = UserSocialHandle::compactKey($clean);
        $plat = UserSocialHandle::normalizePlatform($platform);
        $usersVer = (int) Cache::get('live_chat_users_ver', 1);

        return Cache::remember("find_user_v{$usersVer}_{$plat}_" . md5($uLower), 60, function() use ($uLower, $compact, $plat) {
            // 1. Busca exata na tabela de múltiplos handles (prioridade para a plataforma atual)
            if (User::hasSocialHandlesTable()) {
                $handle = UserSocialHandle::where('plataforma', $plat)
                    ->where('username_normalized', $uLower)
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id')
                    ->first();

                if ($handle) {
                    $u = User::find($handle->user_id);
                    if ($u) return $u;
                }

                // 1b. Busca exata na tabela de múltiplos handles em qualquer plataforma
                $handleAny = UserSocialHandle::where('username_normalized', $uLower)
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id')
                    ->first();

                if ($handleAny) {
                    $u = User::find($handleAny->user_id);
                    if ($u) return $u;
                }
            }

            // 2. Busca exata nas colunas principais legadas (instagram, tiktok, youtube, apelido, nome)
            $user = User::where(function($q) use ($uLower) {
                $q->whereRaw('LOWER(TRIM(LEADING "@" FROM COALESCE(instagram, ""))) = ?', [$uLower])
                  ->orWhereRaw('LOWER(TRIM(LEADING "@" FROM COALESCE(tiktok, ""))) = ?', [$uLower])
                  ->orWhereRaw('LOWER(TRIM(LEADING "@" FROM COALESCE(youtube, ""))) = ?', [$uLower])
                  ->orWhereRaw('LOWER(TRIM(LEADING "@" FROM COALESCE(apelido, ""))) = ?', [$uLower])
                  ->orWhereRaw('LOWER(COALESCE(nome_cliente, "")) = ?', [$uLower])
                  ->orWhereRaw('LOWER(COALESCE(name, "")) = ?', [$uLower]);
            })->first();

            if ($user) return $user;

            // 3. Busca compacta ignorando pontos, underscores, traços e espaços (ex: jessika_camila vs jessikacamila)
            if (mb_strlen($compact, 'UTF-8') >= 4) {
                if (User::hasSocialHandlesTable()) {
                    $handleCompact = UserSocialHandle::where('plataforma', $plat)
                        ->where('username_compact', $compact)
                        ->orderByDesc('updated_at')
                        ->orderByDesc('id')
                        ->first()
                        ?? UserSocialHandle::where('username_compact', $compact)
                            ->orderByDesc('updated_at')
                            ->orderByDesc('id')
                            ->first();

                    if ($handleCompact) {
                        $u = User::find($handleCompact->user_id);
                        if ($u) return $u;
                    }
                }

                $user = User::where(function($q) use ($compact) {
                    $q->where(DB::raw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(instagram, '')), '_', ''), '.', ''), '-', ''), ' ', '')"), $compact)
                      ->orWhere(DB::raw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(tiktok, '')), '_', ''), '.', ''), '-', ''), ' ', '')"), $compact)
                      ->orWhere(DB::raw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(youtube, '')), '_', ''), '.', ''), '-', ''), ' ', '')"), $compact)
                      ->orWhere(DB::raw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(apelido, '')), '_', ''), '.', ''), '-', ''), ' ', '')"), $compact);
                })->first();
                if ($user) return $user;
            }

            return null;
        });
    }

    /**
     * Extrai um número de telefone brasileiro válido de um texto (com DDD)
     */
    public static function extractPhoneNumberFromText($text)
    {
        if (empty($text)) return null;

        $cleanText = (string) $text;

        // 1. Procura formatos comuns com DDD e telefone: (11) 98888-7777, 11 98888 7777, 11 9 8888-7777, etc.
        if (preg_match('/(?:(?:\+|00)?55\s*)?(?:\(?([1-9][0-9])\)?[\s\-\.]*)?(?:(9[\s\-\.]*\d{4})[\s\-\.]*(\d{4})|([2-9]\d{3})[\s\-\.]*(\d{4}))/i', $cleanText, $m)) {
            $ddd = !empty($m[1]) ? $m[1] : null;
            $numPart = '';
            if (!empty($m[2]) && !empty($m[3])) {
                $numPart = preg_replace('/\D/', '', $m[2] . $m[3]);
            } elseif (!empty($m[4]) && !empty($m[5])) {
                $numPart = preg_replace('/\D/', '', $m[4] . $m[5]);
            }

            if ($ddd && strlen($numPart) >= 8) {
                $full = $ddd . $numPart;
                if (strlen($full) === 10 || strlen($full) === 11) {
                    $dddVal = (int)substr($full, 0, 2);
                    if ($dddVal >= 11 && $dddVal <= 99) {
                        return $full;
                    }
                }
            }
        }

        // 2. Extrai sequência contínua de dígitos no texto
        if (preg_match_all('/\d+/', $cleanText, $matches)) {
            $joined = implode('', $matches[0]);
            if (strlen($joined) >= 12 && substr($joined, 0, 2) === '55') {
                $joined = substr($joined, 2);
            }
            if (strlen($joined) === 10 || strlen($joined) === 11) {
                $dddVal = (int)substr($joined, 0, 2);
                if ($dddVal >= 11 && $dddVal <= 99) {
                    return $joined;
                }
            }

            // Testar blocos individuais
            foreach ($matches[0] as $chunk) {
                $chunkClean = $chunk;
                if (strlen($chunkClean) >= 12 && substr($chunkClean, 0, 2) === '55') {
                    $chunkClean = substr($chunkClean, 2);
                }
                if (strlen($chunkClean) === 10 || strlen($chunkClean) === 11) {
                    $dddVal = (int)substr($chunkClean, 0, 2);
                    if ($dddVal >= 11 && $dddVal <= 99) {
                        return $chunkClean;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Busca número de WhatsApp nas mensagens recentes do usuário na live
     */
    public function findPhoneInUserLiveMessages($liveId, $username)
    {
        $cleanUser = trim(ltrim($username, '@'));
        if (empty($cleanUser)) return null;

        $messages = LiveMessage::where('live_id', $liveId)
            ->where(function($q) use ($cleanUser, $username) {
                $q->where('username', $username)
                  ->orWhere('username', '@' . $cleanUser)
                  ->orWhere('username', $cleanUser);
            })
            ->orderBy('id', 'desc')
            ->limit(100)
            ->pluck('message');

        foreach ($messages as $msg) {
            $phone = self::extractPhoneNumberFromText($msg);
            if ($phone) return $phone;
        }

        return null;
    }

    /**
     * Busca usuário por telefone considerando variações com/sem DDI 55 e com/sem 9º dígito móvel brasileiro.
     */
    protected function findUserByPhoneCandidates(string $rawPhone): ?User
    {
        $candidates = \App\Http\Controllers\Api\MetaWhatsappWebhookController::buildPhoneCandidates($rawPhone);
        if (empty($candidates)) {
            return null;
        }

        $users = User::query()
            ->whereIn('whatsapp', $candidates)
            ->orWhereIn('phone', $candidates)
            ->orWhereIn('telefone_principal', $candidates)
            ->get();

        if ($users->count() <= 1) {
            return $users->first();
        }

        return $users->sortByDesc(function ($u) {
            return (int) (DB::table('sacolinhas')->where('user_id', $u->id)->max('live_id') ?? 0);
        })->first();
    }

    /**
     * Vincula retroativamente mensagens do WhatsApp recebidas antes do cadastro do cliente (user_id IS NULL).
     */
    protected function backfillOrphanWhatsappMessagesForUser(User $user, ?string $extraPhone = null, ?int $liveId = null): int
    {
        try {
            $phones = array_filter([
                $extraPhone,
                $user->whatsapp,
                $user->phone,
                $user->telefone_principal,
            ]);

            $candidates = [];
            foreach ($phones as $p) {
                $candidates = array_merge(
                    $candidates,
                    \App\Http\Controllers\Api\MetaWhatsappWebhookController::buildPhoneCandidates((string) $p)
                );
            }
            $candidates = array_values(array_unique(array_filter($candidates)));
            if (empty($candidates)) {
                return 0;
            }

            $fromCandidates = array_map(
                fn ($c) => 'whatsapp:+' . (str_starts_with($c, '55') ? $c : '55' . $c),
                $candidates
            );

            $query = DB::table('whatsapp_messages')
                ->whereNull('user_id')
                ->where(function ($q) use ($candidates, $fromCandidates) {
                    $q->whereIn('wa_id', $candidates)
                        ->orWhereIn('from', $fromCandidates);
                });

            $updates = ['user_id' => $user->id];
            if ($liveId) {
                $rows = (clone $query)->get(['id', 'live_id']);
                $count = 0;
                foreach ($rows as $row) {
                    DB::table('whatsapp_messages')
                        ->where('id', $row->id)
                        ->update([
                            'user_id' => $user->id,
                            'live_id' => $row->live_id ?: $liveId,
                        ]);
                    $count++;
                }
                return $count;
            }

            return $query->update($updates);
        } catch (\Throwable $e) {
            Log::warning('backfillOrphanWhatsappMessagesForUser erro: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Auto-cadastra um cliente com os dados da live e telefone detectado
     */
    public function autoRegisterClientFromLive($username, $phone, $platform = 'instagram', $liveId = null)
    {
        $cleanUser = UserSocialHandle::normalizeUsername($username);
        $cleanPhone = preg_replace('/\D/', '', (string) $phone);
        if (strlen($cleanPhone) >= 12 && str_starts_with($cleanPhone, '55')) {
            $cleanPhone = substr($cleanPhone, 2);
        }
        if (strlen($cleanPhone) === 10 && in_array($cleanPhone[2] ?? '', ['6', '7', '8', '9'], true)) {
            $cleanPhone = substr($cleanPhone, 0, 2) . '9' . substr($cleanPhone, 2);
        }
        $plat = UserSocialHandle::normalizePlatform($platform);
        if (empty($cleanUser) || empty($cleanPhone)) return null;

        // Verificar se já existe por telefone (com/sem 9º dígito) ou username (incluindo múltiplos handles e YouTube)
        $existing = $this->findUserByPhoneCandidates($cleanPhone);

        if (!$existing) {
            $existing = $this->findUserByUsername($cleanUser, $plat);
        }

        if ($existing) {
            $update = [];
            if (empty($existing->whatsapp)) $update['whatsapp'] = $cleanPhone;
            if (empty($existing->phone)) $update['phone'] = $cleanPhone;
            if (empty($existing->telefone_principal)) $update['telefone_principal'] = $cleanPhone;
            if (str_starts_with((string) $existing->name, 'WhatsApp ') || !preg_match('/\p{L}{2,}/u', (string) $existing->name)) {
                $update['name'] = '@' . $cleanUser;
                $update['nome_cliente'] = $cleanUser;
                $update['apelido'] = $cleanUser;
            }
            if (!empty($update)) {
                $existing->update($update);
            }
            $existing->attachSocialHandle($plat, $cleanUser);
            $this->backfillOrphanWhatsappMessagesForUser($existing, $cleanPhone, $liveId ? (int) $liveId : null);
            if ($liveId) {
                $this->syncPendingItemsForUser($liveId, $existing, $cleanUser);
            }
            $this->bumpLiveUsersCacheVersion();
            return $existing;
        }

        $safeEmailUser = strtolower(preg_replace('/[^a-z0-9]/i', '', $cleanUser)) ?: 'cliente';
        $email = "{$safeEmailUser}_{$cleanPhone}@live.sacolinhas.local";
        if (User::where('email', $email)->exists()) {
            $email = "{$safeEmailUser}_{$cleanPhone}_" . uniqid() . "@live.sacolinhas.local";
        }

        $live = $liveId ? Live::find($liveId) : null;
        $brechoId = $live ? ($live->brecho_id ?: 1) : 1;

        $userData = [
            'brecho_id' => null,
            'name' => '@' . $cleanUser,
            'apelido' => $cleanUser,
            'nome_cliente' => $cleanUser,
            'email' => $email,
            'password' => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(16)),
            'role' => 'client',
            'whatsapp' => $cleanPhone,
            'phone' => $cleanPhone,
            'telefone_principal' => $cleanPhone,
        ];
        if ($plat === 'tiktok') {
            $userData['tiktok'] = $cleanUser;
        } elseif ($plat === 'youtube') {
            $userData['youtube'] = $cleanUser;
        } else {
            $userData['instagram'] = $cleanUser;
        }

        $user = User::create($userData);
        $user->attachSocialHandle($plat, $cleanUser, true);

        \App\Models\ClienteLimite::firstOrCreate(
            ['user_id' => $user->id],
            [
                'limite_credito' => 300.00,
                'limite_utilizado' => 0.00,
                'limite_disponivel' => 300.00,
                'ativo' => true,
            ]
        );

        if ($brechoId > 1) {
            \Illuminate\Support\Facades\DB::table('brecho_clientes')->insertOrIgnore([
                'brecho_id' => $brechoId,
                'user_id' => $user->id,
                'origem' => 'live_chat',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Associar foto salva se existir
        $uLower = strtolower($cleanUser);
        $safeAvatarKey = preg_replace('/[^a-z0-9._-]/', '_', $uLower);
        $filename = "avatars/{$safeAvatarKey}.jpg";
        if ($safeAvatarKey !== '' && Storage::disk('public')->exists($filename)) {
            $user->update(['photo' => $filename]);
        }

        $this->backfillOrphanWhatsappMessagesForUser($user, $cleanPhone, $liveId ? (int) $liveId : null);
        if ($liveId) {
            $this->syncPendingItemsForUser($liveId, $user, $cleanUser);
        }

        $this->bumpLiveUsersCacheVersion();
        return $user;
    }

    /**
     * Sincroniza todos os itens pendentes deste usuário para sua sacolinha
     */
    public function syncPendingItemsForUser($liveId, $user, $cleanUser)
    {
        $live = Live::find($liveId);
        $liveBrechoId = $live ? ($live->brecho_id ?: 1) : 1;

        $items = DB::table('live_items')
            ->join('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.live_id', $liveId)
            ->whereNull('live_items.user_id')
            ->where(function($q) use ($cleanUser) {
                $q->whereRaw('LOWER(TRIM(LEADING "@" FROM live_items.buyer_username)) = ?', [strtolower($cleanUser)]);
            })
            ->select('live_items.id as live_item_id', 'live_items.item_id', 'items.preco')
            ->get();

        foreach ($items as $it) {
            // Claim atômico para evitar duplicação na sacolinha se duas requisições sincronizarem no mesmo milissegundo
            $claimed = DB::table('live_items')
                ->where('id', $it->live_item_id)
                ->whereNull('user_id')
                ->update([
                    'user_id' => $user->id,
                    'buyer_name' => $user->name,
                    'updated_at' => now()
                ]);

            if ($claimed === 0) {
                continue;
            }

            $price = $it->preco;
            if ($live && $live->tipo_live === 'precinho') {
                $price = $price * 0.5;
            }

            $existingSacolinha = Sacolinhas::where('item_id', $it->item_id)
                ->where('live_id', $liveId)
                ->where('user_id', $user->id)
                ->first();

            if ($existingSacolinha) {
                $existingSacolinha->update([
                    'user_id' => $user->id,
                    'brecho_id' => $liveBrechoId,
                    'price' => $price,
                    'add_at' => now(),
                    'status' => 'live'
                ]);
            } else {
                Sacolinhas::create([
                    'user_id' => $user->id,
                    'item_id' => $it->item_id,
                    'live_id' => $liveId,
                    'brecho_id' => $liveBrechoId,
                    'price' => $price,
                    'add_at' => now(),
                    'quantity' => 1,
                    'status' => 'live'
                ]);
            }

            Item::where('id', $it->item_id)->update(['status' => 'sacolinha', 'localizacao' => 'Sacolinha']);
        }

        if ($items->isNotEmpty()) {
            DB::table('brecho_clientes')->updateOrInsert(
                [
                    'brecho_id' => $liveBrechoId,
                    'user_id' => $user->id
                ],
                [
                    'origem' => 'live',
                    'updated_at' => now(),
                ]
            );
        }
    }

    /**
     * Verifica se há itens pendentes aguardando telefone e auto-cadastra se telefone for encontrado
     */
    public function checkAndAutoRegisterPendingLiveItems($liveId)
    {
        if (!$liveId || !Schema::hasTable('live_items')) return;

        $pendingItems = DB::table('live_items')
            ->where('live_id', $liveId)
            ->whereNull('user_id')
            ->whereNotNull('buyer_username')
            ->where('buyer_username', '!=', '')
            ->get();

        if ($pendingItems->isEmpty()) return;

        $usernames = $pendingItems->pluck('buyer_username')->unique()->filter();

        foreach ($usernames as $rawUsername) {
            $cleanUser = trim(ltrim($rawUsername, '@'));
            if (empty($cleanUser)) continue;

            // 1. Tenta achar usuário existente (detecta plataforma pelas mensagens da live)
            $detectedPlatform = LiveMessage::where('live_id', $liveId)
                ->where(function ($q) use ($cleanUser) {
                    $q->where('username', $cleanUser)->orWhere('username', '@' . $cleanUser);
                })
                ->orderByDesc('id')
                ->value('plataforma') ?: 'instagram';

            $user = $this->findUserByUsername($cleanUser, $detectedPlatform);

            // 2. Se não encontrou, tenta achar telefone nas mensagens
            if (!$user) {
                $phone = $this->findPhoneInUserLiveMessages($liveId, $cleanUser);
                if ($phone) {
                    $user = $this->autoRegisterClientFromLive($cleanUser, $phone, $detectedPlatform, $liveId);
                }
            }

            // 3. Se agora temos o user, sincroniza todos os itens pendentes dele
            if ($user) {
                $this->syncPendingItemsForUser($liveId, $user, $cleanUser);
            }
        }
    }

    /**
     * Adiciona o item solicitado à sacola do cliente
     */
    public function addToBag(Request $request)
    {
        if (!$request->input('live_id') || $request->input('live_id') === 'null' || $request->input('live_id') === 'undefined') {
            $activeLive = Live::where('ativo', true)->orderBy('id', 'desc')->first() ?? Live::orderBy('id', 'desc')->first();
            if ($activeLive) {
                $request->merge(['live_id' => $activeLive->id]);
            }
        }

        $validated = $request->validate([
            'code_request_id' => 'nullable|exists:live_code_requests,id',
            'user_id' => 'required|exists:users,id',
            'item_id' => 'required|exists:items,id',
            'live_id' => 'required|exists:lives,id'
        ]);

        try {
            $msg = DB::transaction(function () use ($validated) {
                $item = Item::withoutGlobalScopes()->lockForUpdate()->findOrFail($validated['item_id']);
                $live = Live::findOrFail($validated['live_id']);

                $liveBrechoId = $live->brecho_id ?: 1;
                $itemBrechoId = $item->brecho_id ?: 1;

                if ($liveBrechoId != $itemBrechoId) {
                    throw new \Exception("Este produto (#{$item->codigo}) pertence a outro brechó e não pode entrar na live deste brechó!");
                }

                $price = $item->preco;
                if ($live->tipo_live === 'precinho') {
                    $price = $price * 0.5;
                }

                $brechoId = $liveBrechoId;

                // Suporte a estoque múltiplo: se já estiver na sacola desta mesma cliente, incrementa quantidade
                $userExisting = Sacolinhas::where('item_id', $validated['item_id'])
                    ->where('live_id', $validated['live_id'])
                    ->where('user_id', $validated['user_id'])
                    ->where('status', '!=', 'pedido')
                    ->first();

                if ($userExisting) {
                    $userExisting->update([
                        'quantity' => 1,
                        'price' => $price,
                        'updated_at' => now()
                    ]);
                    $msgSuccess = 'Este item já estava na sacola desta cliente (quantidade mantida em 1).';
                } else {
                    // 1. Criar a sacolinha do cliente nesta live (permite colocar o mesmo item em sacolinhas de clientes diferentes)
                    Sacolinhas::create([
                        'user_id' => $validated['user_id'],
                        'item_id' => $validated['item_id'],
                        'live_id' => $validated['live_id'],
                        'brecho_id' => $brechoId,
                        'price' => $price,
                        'add_at' => now(),
                        'quantity' => 1,
                        'status' => 'live'
                    ]);
                    $msgSuccess = 'Item adicionado à sacola com sucesso!';
                }

                // 2. Vincular cliente a este brechó
                DB::table('brecho_clientes')->updateOrInsert(
                    [
                        'brecho_id' => $brechoId,
                        'user_id' => $validated['user_id']
                    ],
                    [
                        'origem' => 'live',
                        'updated_at' => now(),
                    ]
                );

                // 3. Atualizar status do item
                $item->update(['status' => 'sacolinha']);

                // 4. Sincronizar na tabela live_items para que apareça em todas as telas
                if (Schema::hasTable('live_items')) {
                    $buyerUser = User::find($validated['user_id']);
                    $buyerUsername = $buyerUser ? ($buyerUser->instagram ?: ($buyerUser->tiktok ?: ($buyerUser->youtube ?: $buyerUser->name))) : null;
                    $buyerName = $buyerUser ? $buyerUser->name : null;

                    $liveItem = DB::table('live_items')
                        ->where('live_id', $validated['live_id'])
                        ->where('item_id', $validated['item_id'])
                        ->first();

                    if ($liveItem) {
                        DB::table('live_items')
                            ->where('id', $liveItem->id)
                            ->update([
                                'user_id' => $validated['user_id'],
                                'buyer_username' => $buyerUsername,
                                'buyer_name' => $buyerName,
                                'updated_at' => now(),
                            ]);
                    } else {
                        $codigoLive = $this->getNextCodigoLive($validated['live_id']);
                        DB::table('live_items')->insert([
                            'live_id' => $validated['live_id'],
                            'item_id' => $validated['item_id'],
                            'codigo_live' => $codigoLive,
                            'user_id' => $validated['user_id'],
                            'buyer_username' => $buyerUsername,
                            'buyer_name' => $buyerName,
                            'status_movimentacao' => 'enviado',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }

                // 5. Atualizar status do pedido de código se informado
                if (!empty($validated['code_request_id'])) {
                    LiveCodeRequest::where('id', $validated['code_request_id'])->update(['status' => 'added']);
                }

                return $msgSuccess;
            });

            $severinoWhatsappResult = null;
            try {
                $severinoWhatsappResult = app(\App\Services\Ai\SeverinoWhatsappAgentService::class)
                    ->sendLiveItemWonNotification(
                        (int) $validated['user_id'],
                        (int) $validated['item_id'],
                        (int) $validated['live_id']
                    );
            } catch (\Throwable $e) {
                Log::warning('Erro ao enviar notificação Severino em addToBag: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => $msg,
                'severino_whatsapp' => $severinoWhatsappResult,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Ignora uma solicitação de código
     */
    public function ignoreRequest(Request $request)
    {
        $validated = $request->validate([
            'code_request_id' => 'required|exists:live_code_requests,id'
        ]);

        try {
            LiveCodeRequest::where('id', $validated['code_request_id'])->update(['status' => 'ignored']);
            return response()->json(['success' => true, 'message' => 'Solicitação ignorada.']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Associa manualmente um username da live a um cliente do sistema
     */
    public function linkUser(Request $request)
    {
        $validated = $request->validate([
            'username' => 'required|string|max:255',
            'platform' => 'required|in:instagram,tiktok,youtube,whatsapp,instagram_dm',
            'user_id' => 'required|exists:users,id',
            'live_id' => 'nullable|integer'
        ]);

        try {
            $user = User::findOrFail($validated['user_id']);
            $username = trim($validated['username']);
            $cleanUser = UserSocialHandle::normalizeUsername($username);
            if (!$cleanUser) {
                return response()->json(['success' => false, 'message' => 'Username inválido.'], 422);
            }
            $platform = UserSocialHandle::normalizePlatform($validated['platform']);
            $uLower = UserSocialHandle::normalizeKey($cleanUser);

            DB::transaction(function () use ($user, $username, $cleanUser, $platform, $uLower, $request) {
                // 1. Anexar handle social sem sobrescrever outros IGs já vinculados à cliente
                $user->attachSocialHandle($platform, $cleanUser);

                // 2. Se o usuário ainda não tiver foto, tentar associar o avatar salvo deste username
                if (empty($user->photo) || str_contains($user->photo, 'placeholder')) {
                    $safeAvatarKey = preg_replace('/[^a-z0-9._-]/', '_', $uLower);
                    $filename = ($safeAvatarKey !== '' && !str_contains($safeAvatarKey, '..')) ? "avatars/{$safeAvatarKey}.jpg" : null;
                    if ($filename && Storage::disk('public')->exists($filename)) {
                        $user->update(['photo' => $filename]);
                        Cache::forever("avatar_{$uLower}", asset('storage/' . $filename));
                    } else {
                        $lastMsgAvatar = LiveMessage::where(function($q) use ($username, $cleanUser) {
                                $q->where('username', $username)
                                  ->orWhere('username', '@' . $cleanUser)
                                  ->orWhere('username', $cleanUser);
                            })
                            ->whereNotNull('avatar_url')
                            ->where('avatar_url', '!=', '')
                            ->orderByDesc('id')
                            ->value('avatar_url');
                        if ($lastMsgAvatar) {
                            $this->persistUserAvatar($cleanUser, $platform, $lastMsgAvatar, $user->id);
                        }
                    }
                }

                // 3. Associar retroativamente todas as requisições de código desse username
                LiveCodeRequest::where(function($q) use ($username, $cleanUser) {
                        $q->where('username', $username)
                          ->orWhere('username', '@' . $cleanUser)
                          ->orWhere('username', $cleanUser);
                    })
                    ->whereNull('user_id')
                    ->update(['user_id' => $user->id]);

                // 4. Sincronizar itens pendentes para sacolinha se houver live_id
                $liveId = $request->input('live_id');
                if (!$liveId) {
                    $liveId = DB::table('live_items')
                        ->where(function($q) use ($username, $cleanUser) {
                            $q->where('buyer_username', $username)
                              ->orWhere('buyer_username', '@' . $cleanUser)
                              ->orWhere('buyer_username', $cleanUser);
                        })
                        ->orderByDesc('id')
                        ->value('live_id');
                }
                if ($liveId) {
                    $this->syncPendingItemsForUser($liveId, $user, $cleanUser);
                }
                $this->backfillOrphanWhatsappMessagesForUser($user, null, $liveId ? (int) $liveId : null);
            });

            $this->bumpLiveUsersCacheVersion();
            $user->refresh();
            $user->load('socialHandles');
            $phone = $user->whatsapp ?: ($user->phone ?: $user->telefone_principal);
            $platLabel = UserSocialHandle::platformLabel($platform);

            return response()->json([
                'success' => true,
                'message' => "{$platLabel} @{$cleanUser} anexado com sucesso a {$user->name}!",
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'phone' => $phone,
                    'whatsapp' => $phone,
                    'instagram' => $user->instagram,
                    'tiktok' => $user->tiktok,
                    'youtube' => $user->youtube,
                    'social_handles' => $user->getSerializedSocialHandles(),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Cadastro Prévio do IG e Vinculação de Telefone
     */
    public function preRegisterUser(Request $request)
    {
        $validated = $request->validate([
            'username' => 'required|string|max:255',
            'phone' => 'required|string|min:8|max:30',
            'platform' => 'nullable|string|in:instagram,tiktok,youtube,whatsapp,instagram_dm',
            'live_id' => 'nullable|integer'
        ]);

        try {
            $username = trim($validated['username']);
            $cleanUser = UserSocialHandle::normalizeUsername($username);
            $rawPlat = strtolower(trim((string) ($validated['platform'] ?? 'instagram')));
            $isWhatsappOnlyInput = ($rawPlat === 'whatsapp');
            $platform = UserSocialHandle::normalizePlatform($rawPlat);
            $rawPhone = $validated['phone'];
            $phoneDigits = preg_replace('/\D/', '', $rawPhone);
            $liveId = $validated['live_id'] ?? null;

            if (empty($cleanUser)) {
                return response()->json(['success' => false, 'message' => 'Username inválido.'], 422);
            }

            if (strlen($phoneDigits) < 8) {
                return response()->json(['success' => false, 'message' => 'Informe um número de telefone válido com DDD.'], 422);
            }

            if (strlen($phoneDigits) >= 12 && substr($phoneDigits, 0, 2) === '55') {
                $phoneDigits = substr($phoneDigits, 2);
            }
            if (strlen($phoneDigits) === 10 && in_array($phoneDigits[2] ?? '', ['6', '7', '8', '9'], true)) {
                $phoneDigits = substr($phoneDigits, 0, 2) . '9' . substr($phoneDigits, 2);
            }

            DB::beginTransaction();

            // 1. Procurar cliente por telefone primeiro (incluindo variações com/sem 9º dígito)
            $user = $this->findUserByPhoneCandidates($phoneDigits);

            // 2. Se não achou por telefone, procurar por username na plataforma (incluindo múltiplos handles e YouTube)
            if (!$user && !$isWhatsappOnlyInput) {
                $user = $this->findUserByUsername($cleanUser, $platform);
            }

            if ($user) {
                // Atualiza telefone e anexa handle sem apagar outros já existentes
                $updates = [];
                if (empty($user->whatsapp) || empty($user->phone)) {
                    $updates['whatsapp'] = $phoneDigits;
                    $updates['phone'] = $phoneDigits;
                    $updates['telefone_principal'] = $phoneDigits;
                }
                if (!$isWhatsappOnlyInput && (str_starts_with((string) $user->name, 'WhatsApp ') || !preg_match('/\p{L}{2,}/u', (string) $user->name))) {
                    $updates['name'] = '@' . $cleanUser;
                    $updates['nome_cliente'] = $cleanUser;
                    $updates['apelido'] = $cleanUser;
                }
                if (!empty($updates)) {
                    $user->update($updates);
                }
                if (!$isWhatsappOnlyInput && preg_match('/[\p{L}\p{N}]/u', $cleanUser)) {
                    $user->attachSocialHandle($platform, $cleanUser);
                }
            } else {
                // Criar novo Cliente
                $hasHandle = !$isWhatsappOnlyInput && preg_match('/[\p{L}\p{N}]/u', $cleanUser);
                $nomeFormatado = $hasHandle ? ('@' . $cleanUser) : ('WhatsApp ' . $phoneDigits);
                $nomeParaEmail = strtolower(preg_replace('/[^a-z0-9]/', '', $cleanUser));
                $emailAutomatico = ($nomeParaEmail ?: 'cliente_' . $phoneDigits) . '@mania.com';
                if (User::where('email', $emailAutomatico)->exists()) {
                    $emailAutomatico = ($nomeParaEmail ?: 'cliente_' . $phoneDigits) . '_' . time() . '@mania.com';
                }

                $user = Cliente::create([
                    'name' => $nomeFormatado,
                    'nome_cliente' => $hasHandle ? $cleanUser : $nomeFormatado,
                    'apelido' => $hasHandle ? $cleanUser : $phoneDigits,
                    'email' => $emailAutomatico,
                    'password' => Hash::make('123456'),
                    'role' => 'client',
                    'instagram' => ($hasHandle && $platform === 'instagram') ? $cleanUser : null,
                    'tiktok' => ($hasHandle && $platform === 'tiktok') ? $cleanUser : null,
                    'youtube' => ($hasHandle && $platform === 'youtube') ? $cleanUser : null,
                    'whatsapp' => $phoneDigits,
                    'phone' => $phoneDigits,
                    'telefone_principal' => $phoneDigits,
                ]);
                if ($hasHandle) {
                    $user->attachSocialHandle($platform, $cleanUser, true);
                }

                \App\Models\ClienteLimite::firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'limite_credito' => 300.00,
                        'limite_utilizado' => 0.00,
                        'limite_disponivel' => 300.00,
                        'ativo' => true,
                    ]
                );
            }

            // Retro-vincula mensagens do WhatsApp (user_id IS NULL) desse número para aparecer no /admin/chat!
            $this->backfillOrphanWhatsappMessagesForUser($user, $phoneDigits, $liveId ? (int) $liveId : null);

            // Associar live_code_requests
            LiveCodeRequest::where(function($q) use ($cleanUser, $username) {
                    $q->where('username', $username)
                      ->orWhere('username', '@' . $cleanUser)
                      ->orWhere('username', $cleanUser);
                })
                ->whereNull('user_id')
                ->update(['user_id' => $user->id]);

            // Se temos a liveId, sincroniza itens pendentes deste usuário
            if (!$liveId) {
                $liveId = DB::table('live_items')
                    ->where(function($q) use ($username, $cleanUser) {
                        $q->where('buyer_username', $username)
                          ->orWhere('buyer_username', '@' . $cleanUser)
                          ->orWhere('buyer_username', $cleanUser);
                    })
                    ->orderByDesc('id')
                    ->value('live_id');
            }

            if ($liveId) {
                $this->syncPendingItemsForUser($liveId, $user, $cleanUser);
            }

            if (auth()->check() && auth()->user()->isBrechoParceiro()) {
                DB::table('brecho_clientes')->insertOrIgnore([
                    'brecho_id' => auth()->user()->brecho_id,
                    'user_id' => $user->id,
                    'origem' => 'live_chat',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::commit();

            $this->bumpLiveUsersCacheVersion();
            $user->refresh();
            $user->load('socialHandles');

            return response()->json([
                'success' => true,
                'message' => "Cliente @{$cleanUser} vinculado com sucesso!",
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'phone' => $phoneDigits,
                    'whatsapp' => $phoneDigits,
                    'instagram' => $user->instagram,
                    'tiktok' => $user->tiktok,
                    'youtube' => $user->youtube,
                    'social_handles' => $user->getSerializedSocialHandles(),
                ]
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("[LiveChat] Erro no preRegisterUser: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erro ao realizar cadastro prévio: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Cria rapidamente um cliente novo apenas com o username da rede social (aguardando telefone)
     */
    public function createQuickClient(Request $request)
    {
        $validated = $request->validate([
            'username' => 'required|string|max:255',
            'platform' => 'nullable|string|in:instagram,tiktok,youtube,whatsapp,instagram_dm',
            'live_id' => 'nullable|integer'
        ]);

        try {
            $username = trim($validated['username']);
            $cleanUser = UserSocialHandle::normalizeUsername($username);
            $platform = UserSocialHandle::normalizePlatform($validated['platform'] ?? 'instagram');
            $liveId = $validated['live_id'] ?? null;

            if (empty($cleanUser)) {
                return response()->json(['success' => false, 'message' => 'Username inválido.'], 422);
            }

            DB::beginTransaction();

            // 1. Verificar se já existe por username (incluindo múltiplos handles e YouTube)
            $user = $this->findUserByUsername($cleanUser, $platform);

            $isNew = false;
            if (!$user) {
                $isNew = true;
                $nomeFormatado = '@' . $cleanUser;
                $nomeParaEmail = strtolower(preg_replace('/[^a-z0-9]/', '', $cleanUser));
                $emailAutomatico = ($nomeParaEmail ?: 'cliente' . time()) . '_' . time() . '@mania.com';

                $user = Cliente::create([
                    'name' => $nomeFormatado,
                    'nome_cliente' => $cleanUser,
                    'apelido' => $cleanUser,
                    'email' => $emailAutomatico,
                    'password' => Hash::make(\Illuminate\Support\Str::random(16)),
                    'role' => 'client',
                    'instagram' => $platform === 'instagram' ? $cleanUser : null,
                    'tiktok' => $platform === 'tiktok' ? $cleanUser : null,
                    'youtube' => $platform === 'youtube' ? $cleanUser : null,
                    'whatsapp' => null,
                    'phone' => null,
                    'telefone_principal' => null,
                ]);
                $user->attachSocialHandle($platform, $cleanUser, true);

                \App\Models\ClienteLimite::create([
                    'user_id' => $user->id,
                    'limite_credito' => 300.00,
                    'limite_utilizado' => 0.00,
                    'limite_disponivel' => 300.00,
                    'ativo' => true,
                ]);
            } else {
                // Se já existe, anexa o handle sem sobrescrever os existentes
                $user->attachSocialHandle($platform, $cleanUser);
            }

            // 2. Associar live_code_requests
            LiveCodeRequest::where(function($q) use ($cleanUser, $username) {
                    $q->where('username', $username)
                      ->orWhere('username', '@' . $cleanUser)
                      ->orWhere('username', $cleanUser);
                })
                ->whereNull('user_id')
                ->update(['user_id' => $user->id]);

            // 3. Se temos liveId, sincroniza itens pendentes deste usuário
            if (!$liveId) {
                $liveId = DB::table('live_items')
                    ->where(function($q) use ($username, $cleanUser) {
                        $q->where('buyer_username', $username)
                          ->orWhere('buyer_username', '@' . $cleanUser)
                          ->orWhere('buyer_username', $cleanUser);
                    })
                    ->orderByDesc('id')
                    ->value('live_id');
            }

            if ($liveId) {
                $this->syncPendingItemsForUser($liveId, $user, $cleanUser);
            }

            if (auth()->check() && auth()->user()->isBrechoParceiro()) {
                DB::table('brecho_clientes')->insertOrIgnore([
                    'brecho_id' => auth()->user()->brecho_id,
                    'user_id' => $user->id,
                    'origem' => 'live_chat',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::commit();

            $this->bumpLiveUsersCacheVersion();
            $user->refresh();
            $user->load('socialHandles');

            $phone = $user->whatsapp ?: ($user->phone ?: $user->telefone_principal);
            $hasPhone = !empty($phone) && strlen(preg_replace('/\D/', '', $phone)) >= 8;

            return response()->json([
                'success' => true,
                'message' => $isNew ? "Cliente @{$cleanUser} cadastrado com sucesso!" : "Cliente @{$cleanUser} vinculado!",
                'is_new' => $isNew,
                'has_phone' => $hasPhone,
                'phone' => $hasPhone ? preg_replace('/\D/', '', $phone) : null,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $cleanUser,
                    'platform' => $platform,
                    'phone' => $user->phone,
                    'whatsapp' => $user->whatsapp,
                    'instagram' => $user->instagram,
                    'tiktok' => $user->tiktok,
                    'youtube' => $user->youtube,
                    'social_handles' => $user->getSerializedSocialHandles(),
                ]
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("[LiveChat] Erro no createQuickClient: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erro ao cadastrar cliente: ' . $e->getMessage()
            ], 500);
        }
    }

    public function togglePause(Request $request)
    {
        $current = Cache::get('live_capture_paused', false);
        $new = !$current;
        Cache::put('live_capture_paused', $new);
        return response()->json(['success' => true, 'is_paused' => $new]);
    }

    public function toggleInstagram(Request $request)
    {
        $action = $request->input('action');
        $username = $request->input('username', 'de_minha_mania');

        if ($action === 'stop') {
            Cache::put('instagram_capture_stopped', true, 86400);
            Cache::put('insta_capture_active', false);
            try {
                Http::timeout(3)->post('http://172.17.0.1:3002/disconnect');
            } catch (\Exception $e) {
                try {
                    Http::timeout(2)->post('http://127.0.0.1:3002/disconnect');
                } catch (\Exception $e2) {}
            }
        } else {
            Cache::forget('instagram_capture_stopped');
            Cache::put('insta_capture_active', true, 86400);
            try {
                Http::timeout(5)->post('http://172.17.0.1:3002/connect', [
                    'username' => $username
                ]);
            } catch (\Exception $e) {
                try {
                    Http::timeout(3)->post('http://127.0.0.1:3002/connect', [
                        'username' => $username
                    ]);
                } catch (\Exception $e2) {}
            }
        }
        return response()->json([
            'success' => true,
            'insta_active' => Cache::get('insta_capture_active', false) && !Cache::get('instagram_capture_stopped', false)
        ]);
    }

    public function toggleTiktok(Request $request)
    {
        $action = $request->input('action');
        $username = $request->input('username', '_minhamania');

        if ($action === 'stop') {
            Cache::put('tiktok_capture_stopped', true, 86400);
            Cache::put('tiktok_capture_active', false);
            try {
                Http::timeout(3)->post('http://172.17.0.1:3001/disconnect');
            } catch (\Exception $e) {
                try {
                    Http::timeout(2)->post('http://127.0.0.1:3001/disconnect');
                } catch (\Exception $e2) {}
            }
        } else {
            Cache::forget('tiktok_capture_stopped');
            Cache::put('tiktok_capture_active', true, 86400);
            try {
                Http::timeout(5)->post('http://172.17.0.1:3001/connect', [
                    'username' => $username
                ]);
            } catch (\Exception $e) {
                try {
                    Http::timeout(3)->post('http://127.0.0.1:3001/connect', [
                        'username' => $username
                    ]);
                } catch (\Exception $e2) {}
            }
        }

        return response()->json([
            'success' => true,
            'tiktok_active' => Cache::get('tiktok_capture_active', false) && !Cache::get('tiktok_capture_stopped', false)
        ]);
    }

    public function toggleYoutube(Request $request)
    {
        $action = $request->input('action');

        if ($action === 'stop') {
            Cache::put('youtube_capture_stopped', true, 86400);
            Cache::put('youtube_capture_active', false);
        } else {
            Cache::forget('youtube_capture_stopped');
            Cache::put('youtube_capture_active', true, 86400);
        }

        return response()->json([
            'success' => true,
            'youtube_active' => !Cache::get('youtube_capture_stopped', false)
        ]);
    }

    /**
     * Envia mensagem manual ou pronta para os chats da live (YouTube via API oficial; Instagram/TikTok via fila da Extensão).
     * Exclusivo Matriz (Minha Mania).
     */
    public function sendOutboundChatMessage(Request $request)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Acesso exclusivo da Matriz.');

        $validated = $request->validate([
            'live_id'     => ['required', 'integer', 'exists:lives,id'],
            'message'     => ['required', 'string', 'min:2', 'max:280'],
            'platforms'   => ['required', 'array', 'min:1'],
            'platforms.*' => ['in:youtube,instagram,tiktok'],
            'reason'      => ['nullable', 'string', 'max:40'],
        ]);

        $res = app(\App\Services\Live\LiveChatOutboundService::class)->dispatchMessage(
            (int) $validated['live_id'],
            trim((string) $validated['message']),
            $validated['platforms'],
            $validated['reason'] ?? 'manual_broadcast'
        );

        return response()->json($res, !empty($res['success']) ? 200 : 422);
    }

    /**
     * Endpoint CORS consultado pela Extensão do Chrome para buscar mensagens pendentes de envio no chat do Instagram/TikTok Live.
     */
    public function getOutboundQueue(Request $request)
    {
        if ($request->isMethod('OPTIONS')) {
            return response()->json([], 200)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Accept');
        }

        if (!Schema::hasTable('live_chat_outbound_messages')) {
            return response()->json(['success' => true, 'items' => []])
                ->header('Access-Control-Allow-Origin', '*');
        }

        $platform = strtolower(trim((string) $request->query('platform', 'instagram')));
        $requestedLiveId = (int) $request->query('live_id', 0);

        // Sempre prioriza a live ativa atual da Matriz (evita que um live_id antigo preso no localStorage do Chrome bloqueie a fila!)
        $activeLiveId = (int) (Live::where('ativo', 1)
            ->whereNull('encerrada_em')
            ->where(function ($q) {
                $q->whereNull('brecho_id')->orWhere('brecho_id', 1);
            })
            ->orderByDesc('id')
            ->value('id') ?? 0);

        $targetLiveId = $activeLiveId > 0 ? $activeLiveId : $requestedLiveId;

        $query = DB::table('live_chat_outbound_messages')
            ->where('platform', $platform)
            ->where('status', 'pending')
            ->where('created_at', '>=', now()->subMinutes(15))
            ->orderBy('id', 'asc')
            ->limit(3);

        if ($targetLiveId > 0) {
            $query->where('live_id', $targetLiveId);
        }

        $items = $query->get(['id', 'live_id', 'platform', 'message', 'reason', 'created_at']);

        return response()->json([
            'success' => true,
            'items'   => $items,
        ])->header('Access-Control-Allow-Origin', '*');
    }

    /**
     * Endpoint CORS chamado pela Extensão do Chrome após enviar (ou falhar) uma mensagem da fila de saída.
     */
    public function ackOutboundQueue(Request $request)
    {
        if ($request->isMethod('OPTIONS')) {
            return response()->json([], 200)
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Accept');
        }

        if (!Schema::hasTable('live_chat_outbound_messages')) {
            return response()->json(['success' => false])
                ->header('Access-Control-Allow-Origin', '*');
        }

        $id = (int) $request->input('id', 0);
        $status = $request->input('status') === 'failed' ? 'failed' : 'sent';
        $error = $request->input('error');

        if ($id > 0) {
            DB::table('live_chat_outbound_messages')
                ->where('id', $id)
                ->update([
                    'status'        => $status,
                    'sent_at'       => $status === 'sent' ? now() : null,
                    'error_message' => $error ? mb_substr((string) $error, 0, 250) : null,
                    'updated_at'    => now(),
                ]);
        }

        return response()->json(['success' => true])
            ->header('Access-Control-Allow-Origin', '*');
    }

    /**
     * Retorna a live ativa para o serviço TikTok Listener (Node.js)
     */
    public function getActiveTiktokLives()
    {
        if (Cache::get('tiktok_capture_stopped', false) || Cache::get('live_capture_paused', false)) {
            return response()->json([
                'success' => true,
                'active_live' => null
            ])->header('Access-Control-Allow-Origin', '*');
        }

        $activeLive = Live::where('ativo', true)
            ->whereNull('encerrada_em')
            ->orderBy('id', 'desc')
            ->first();

        if (!$activeLive) {
            return response()->json([
                'success' => true,
                'active_live' => null
            ])->header('Access-Control-Allow-Origin', '*');
        }

        $tiktokUsername = config('app.tiktok_username', '_minhamania');

        return response()->json([
            'success' => true,
            'active_live' => [
                'username' => $tiktokUsername,
                'live_id' => $activeLive->id
            ]
        ])->header('Access-Control-Allow-Origin', '*');
    }


    public function toggleMarkMessage(Request $request)
    {
        $validated = $request->validate([
            'message_id' => 'required|exists:live_messages,id'
        ]);

        $message = LiveMessage::findOrFail($validated['message_id']);
        $message->is_marked = !$message->is_marked;
        $message->save();

        return response()->json([
            'success' => true,
            'is_marked' => $message->is_marked,
            'message_id' => $message->id
        ]);
    }

    public function updateUserPhone(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'phone' => 'required|string|min:8'
        ]);

        $user = User::findOrFail($request->input('user_id'));
        $cleanPhone = preg_replace('/\D/', '', $request->input('phone'));

        if (strlen($cleanPhone) >= 12 && substr($cleanPhone, 0, 2) === '55') {
            $cleanPhone = substr($cleanPhone, 2);
        }

        $user->whatsapp = $cleanPhone;
        $user->phone = $cleanPhone;
        $user->telefone_principal = $cleanPhone;
        $user->save();

        if (!empty($user->instagram)) {
            Cache::forget("find_user_instagram_" . strtolower(ltrim($user->instagram, '@')));
        }
        if (!empty($user->tiktok)) {
            Cache::forget("find_user_tiktok_" . strtolower(ltrim($user->tiktok, '@')));
        }
        $this->bumpLiveUsersCacheVersion();

        return response()->json([
            'success' => true,
            'phone' => $cleanPhone,
            'message' => 'WhatsApp atualizado com sucesso!'
        ]);
    }

    /**
     * Resolve o avatar do TikTok em tempo real via scraper mobile
     */
    public static function resolveTikTokAvatar($username)
    {
        $cleanUser = ltrim(trim($username), '@');
        if (empty($cleanUser)) return null;

        $cacheKey = "tt_avatar_" . strtolower($cleanUser);
        return Cache::remember($cacheKey, 86400 * 7, function () use ($cleanUser, $username) {
            // 1. Verificar se já temos em alguma mensagem anterior
            $existing = LiveMessage::where('username', $username)
                ->whereNotNull('avatar_url')
                ->where('avatar_url', '!=', '')
                ->orderByDesc('id')
                ->value('avatar_url');
            if ($existing) return $existing;

            // 2. Tentar scraper mobile do TikTok
            try {
                $url = "https://www.tiktok.com/@" . $cleanUser;
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (iPhone; CPU iPhone OS 16_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.5 Mobile/15E148 Safari/604.1');
                curl_setopt($ch, CURLOPT_TIMEOUT, 3);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Accept-Language: pt-BR,pt;q=0.9,en-US;q=0.8,en;q=0.7',
                    'Upgrade-Insecure-Requests: 1'
                ]);
                $html = curl_exec($ch);
                curl_close($ch);

                $avatar = null;
                if (preg_match('/"avatarLarger"\s*:\s*"([^"]+)"/', $html, $m)) {
                    $avatar = json_decode('"' . $m[1] . '"');
                } elseif (preg_match('/"avatarMedium"\s*:\s*"([^"]+)"/', $html, $m)) {
                    $avatar = json_decode('"' . $m[1] . '"');
                } elseif (preg_match('/"avatarThumb"\s*:\s*"([^"]+)"/', $html, $m)) {
                    $avatar = json_decode('"' . $m[1] . '"');
                } elseif (preg_match('/<meta\s+property="og:image"\s+content="([^"]+)"/', $html, $m)) {
                    $avatar = $m[1];
                }

                if ($avatar) {
                    $avatar = html_entity_decode((string)$avatar, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    LiveMessage::where('username', $username)
                        ->where(function($q) {
                            $q->whereNull('avatar_url')->orWhere('avatar_url', '');
                        })
                        ->update(['avatar_url' => $avatar]);
                    return $avatar;
                }
            } catch (\Exception $e) {}

            return null;
        });
    }

    /**
     * Cadastro Rápido de Cliente direto do Chat da Transmissão
     */
    public function quickStoreClient(Request $request)
    {
        $request->validate([
            'name' => 'nullable|string|max:255',
            'instagram' => 'nullable|string|max:500',
            'tiktok' => 'nullable|string|max:500',
            'youtube' => 'nullable|string|max:500',
            'social_handles' => 'nullable|array',
            'telefone' => 'nullable|string|max:50',
            'whatsapp' => 'nullable|string|max:50',
            'phone' => 'nullable|string|max:50',
            'limite_credito' => 'nullable|numeric|min:0',
            'live_id' => 'nullable|integer',
        ]);

        try {
            DB::beginTransaction();

            $nomeCliente = trim((string) ($request->input('name') ?: ''));
            $socialInput = is_array($request->input('social_handles')) ? $request->input('social_handles') : [];

            $instaHandles = UserSocialHandle::parseMultipleInput(
                !empty($socialInput['instagram']) ? $socialInput['instagram'] : ($request->input('instagram') ?: '')
            );
            $tiktokHandles = UserSocialHandle::parseMultipleInput(
                !empty($socialInput['tiktok']) ? $socialInput['tiktok'] : ($request->input('tiktok') ?: '')
            );
            $youtubeHandles = UserSocialHandle::parseMultipleInput(
                !empty($socialInput['youtube']) ? $socialInput['youtube'] : ($request->input('youtube') ?: '')
            );

            $primaryInsta = $instaHandles[0] ?? null;
            $primaryTiktok = $tiktokHandles[0] ?? null;
            $primaryYoutube = $youtubeHandles[0] ?? null;

            if (empty($nomeCliente)) {
                if (!empty($primaryInsta)) {
                    $nomeCliente = '@' . $primaryInsta;
                } elseif (!empty($primaryYoutube)) {
                    $nomeCliente = '@' . $primaryYoutube;
                } elseif (!empty($primaryTiktok)) {
                    $nomeCliente = '@' . $primaryTiktok;
                } else {
                    return response()->json([
                        'success' => false,
                        'message' => 'Preencha pelo menos o Nome, Instagram, YouTube ou TikTok.'
                    ], 422);
                }
            }

            $nomeParaEmail = strtolower(preg_replace('/[^a-z0-9]/', '', $nomeCliente));
            $emailAutomatico = ($nomeParaEmail ?: 'cliente' . time()) . '@mania.com';
            if (User::where('email', $emailAutomatico)->exists()) {
                $emailAutomatico = ($nomeParaEmail ?: 'cliente') . '_' . time() . '@mania.com';
            }

            $rawPhone = $request->input('telefone') ?: ($request->input('whatsapp') ?: $request->input('phone'));
            $phoneDigits = $rawPhone ? preg_replace('/\D/', '', $rawPhone) : null;
            if ($phoneDigits && strlen($phoneDigits) >= 12 && substr($phoneDigits, 0, 2) === '55') {
                $phoneDigits = substr($phoneDigits, 2);
            }
            if ($phoneDigits && strlen($phoneDigits) === 10 && in_array($phoneDigits[2] ?? '', ['6', '7', '8', '9'], true)) {
                $phoneDigits = substr($phoneDigits, 0, 2) . '9' . substr($phoneDigits, 2);
            }

            $existingProvisional = $phoneDigits ? $this->findUserByPhoneCandidates($phoneDigits) : null;
            $limiteCredito = $request->filled('limite_credito') ? (float) $request->limite_credito : 300.00;

            if ($existingProvisional && (str_starts_with((string) $existingProvisional->name, 'WhatsApp ') || !preg_match('/\p{L}{2,}/u', (string) $existingProvisional->name))) {
                $cliente = Cliente::findOrFail($existingProvisional->id);
                $cliente->update([
                    'name' => $nomeCliente,
                    'nome_cliente' => $nomeCliente,
                    'apelido' => $primaryInsta ?: ($primaryYoutube ?: ($primaryTiktok ?: $nomeCliente)),
                    'instagram' => $primaryInsta ?: $cliente->instagram,
                    'tiktok' => $primaryTiktok ?: $cliente->tiktok,
                    'youtube' => $primaryYoutube ?: $cliente->youtube,
                    'whatsapp' => $phoneDigits ?: $cliente->whatsapp,
                    'phone' => $phoneDigits ?: $cliente->phone,
                    'telefone_principal' => $phoneDigits ?: $cliente->telefone_principal,
                ]);
            } else {
                $cliente = Cliente::create([
                    'name' => $nomeCliente,
                    'nome_cliente' => $nomeCliente,
                    'apelido' => $primaryInsta ?: ($primaryYoutube ?: ($primaryTiktok ?: $nomeCliente)),
                    'email' => $emailAutomatico,
                    'password' => Hash::make('123456'),
                    'role' => 'client',
                    'instagram' => $primaryInsta,
                    'tiktok' => $primaryTiktok,
                    'youtube' => $primaryYoutube,
                    'whatsapp' => $phoneDigits,
                    'phone' => $phoneDigits,
                    'telefone_principal' => $phoneDigits,
                ]);
            }

            $cliente->syncSocialHandles([
                'instagram' => $instaHandles,
                'tiktok' => $tiktokHandles,
                'youtube' => $youtubeHandles,
            ]);

            \App\Models\ClienteLimite::firstOrCreate(
                ['user_id' => $cliente->id],
                [
                    'limite_credito' => $limiteCredito,
                    'limite_utilizado' => 0.00,
                    'limite_disponivel' => $limiteCredito,
                    'ativo' => true,
                ]
            );

            $liveId = $request->input('live_id');
            if ($phoneDigits) {
                $this->backfillOrphanWhatsappMessagesForUser($cliente, $phoneDigits, $liveId ? (int) $liveId : null);
            }
            $allHandlesToSync = array_values(array_unique(array_filter(array_merge(
                $instaHandles,
                $tiktokHandles,
                $youtubeHandles,
                [UserSocialHandle::normalizeUsername($nomeCliente)]
            ))));

            foreach ($allHandlesToSync as $cleanUser) {
                LiveCodeRequest::where(function($q) use ($cleanUser) {
                        $q->where('username', $cleanUser)
                          ->orWhere('username', '@' . $cleanUser);
                    })
                    ->whereNull('user_id')
                    ->update(['user_id' => $cliente->id]);

                $syncLiveId = $liveId;
                if (!$syncLiveId) {
                    $syncLiveId = DB::table('live_items')
                        ->where(function($q) use ($cleanUser) {
                            $q->where('buyer_username', $cleanUser)
                              ->orWhere('buyer_username', '@' . $cleanUser);
                        })
                        ->orderByDesc('id')
                        ->value('live_id');
                }

                if ($syncLiveId) {
                    $this->syncPendingItemsForUser($syncLiveId, $cliente, $cleanUser);
                }
            }

            if (auth()->check() && auth()->user()->isBrechoParceiro()) {
                DB::table('brecho_clientes')->insertOrIgnore([
                    'brecho_id' => auth()->user()->brecho_id,
                    'user_id' => $cliente->id,
                    'origem' => 'live_chat',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::commit();
            $this->bumpLiveUsersCacheVersion();
            $cliente->refresh();
            $cliente->load('socialHandles');

            return response()->json([
                'success' => true,
                'message' => "Cliente {$cliente->name} cadastrado com sucesso!",
                'client' => [
                    'id' => $cliente->id,
                    'name' => $cliente->name,
                    'instagram' => $cliente->instagram,
                    'tiktok' => $cliente->tiktok,
                    'youtube' => $cliente->youtube,
                    'social_handles' => $cliente->getSerializedSocialHandles(),
                    'whatsapp' => $cliente->whatsapp,
                    'phone' => $cliente->phone,
                    'limite_credito' => $limiteCredito
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("[LiveChat] Erro ao cadastrar cliente rápido: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erro ao salvar cliente: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Cadastro Rápido de Produto direto do Chat da Transmissão
     */
    public function quickStoreProduct(Request $request)
    {
        $request->validate([
            'descricao' => 'required|string|max:255',
            'preco' => 'required',
            'tamanho' => 'nullable|string|max:50',
            'cor' => 'nullable|string|max:50',
            'live_id' => 'nullable|integer',
        ], [
            'descricao.required' => 'Informe a descrição do produto.',
            'preco.required' => 'Informe o preço de venda.',
        ]);

        try {
            DB::beginTransaction();

            $brechoId = auth()->check() && !empty(auth()->user()->brecho_id) ? auth()->user()->brecho_id : 1;
            $codigo = ItemController::generateNextCodigo($brechoId);

            $precoRaw = $request->input('preco');
            $precoClean = str_replace(['R$', ' ', '.'], '', $precoRaw);
            $precoFloat = (float) str_replace(',', '.', $precoClean);

            $custoRaw = $request->input('custo');
            $comissaoPercent = (float) $request->input('comissao_percent', 20);
            if ($custoRaw !== null && $custoRaw !== '') {
                $custoClean = str_replace(['R$', ' ', '.'], '', $custoRaw);
                $custoFloat = (float) str_replace(',', '.', $custoClean);
            } else {
                // Cálculo automático: Custo = Preço - (Preço * comissão%)
                $custoFloat = round($precoFloat * (1 - ($comissaoPercent / 100)), 2);
            }

            $desc = trim($request->input('descricao'));
            $tamanho = trim($request->input('tamanho') ?: '');
            $cor = trim($request->input('cor') ?: '');

            $item = Item::create([
                'brecho_id' => $brechoId,
                'codigo' => $codigo,
                'nome_do_produto' => $desc,
                'descricao' => $desc,
                'tamanho' => $tamanho ?: null,
                'cor' => $cor ?: null,
                'preco' => $precoFloat,
                'custo' => $custoFloat,
                'estado' => 'Seminovo',
                'status' => 'disponivel',
            ]);

            $codigoLive = null;
            $liveItemId = null;
            $liveId = $request->input('live_id');

            if ($liveId && $request->boolean('link_to_live', true)) {
                $live = Live::find($liveId);
                if ($live) {
                    $nextCodigoLive = (int) $this->getNextCodigoLive($live->id);
                    $codigoLive = $nextCodigoLive;

                    $liveItemId = DB::table('live_items')->insertGetId([
                        'live_id' => $live->id,
                        'item_id' => $item->id,
                        'codigo_live' => $nextCodigoLive,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Produto '{$item->nome_do_produto}' (Cód: {$item->codigo}) cadastrado com sucesso!",
                'item' => [
                    'id' => $item->id,
                    'codigo' => $item->codigo,
                    'nome' => $item->nome_do_produto,
                    'descricao' => $item->descricao,
                    'tamanho' => $item->tamanho,
                    'cor' => $item->cor,
                    'preco' => $item->preco,
                    'custo' => $item->custo,
                    'preco_formatado' => 'R$ ' . number_format($item->preco, 2, ',', '.'),
                    'custo_formatado' => 'R$ ' . number_format($item->custo, 2, ',', '.'),
                    'codigo_live' => $codigoLive,
                    'live_item_id' => $liveItemId
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("[LiveChat] Erro ao cadastrar produto rápido: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erro ao cadastrar produto: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Retorna os últimos 5 itens registrados na live (ou no sistema) para clonagem rápida
     */
    public function getRecentItems(Request $request, $liveId)
    {
        $brechoId = auth()->check() && !empty(auth()->user()->brecho_id) ? auth()->user()->brecho_id : 1;

        $liveItems = [];
        if (Schema::hasTable('live_items')) {
            $liveItems = DB::table('live_items')
                ->join('items', 'live_items.item_id', '=', 'items.id')
                ->where('live_items.live_id', $liveId)
                ->orderByDesc('live_items.id')
                ->limit(5)
                ->select([
                    'items.id',
                    'items.codigo',
                    'live_items.codigo_live',
                    'items.nome_do_produto',
                    'items.descricao',
                    'items.tamanho',
                    'items.cor',
                    'items.preco',
                    'items.custo',
                    'live_items.created_at'
                ])
                ->get()
                ->toArray();
        }

        $items = $liveItems;
        if (count($items) < 5) {
            $existingIds = array_filter(array_column($items, 'id'));
            $needed = 5 - count($items);
            $fallback = Item::where('brecho_id', $brechoId)
                ->when(!empty($existingIds), function($q) use ($existingIds) {
                    $q->whereNotIn('id', $existingIds);
                })
                ->orderByDesc('id')
                ->limit($needed)
                ->get(['id', 'codigo', 'nome_do_produto', 'descricao', 'tamanho', 'cor', 'preco', 'custo', 'created_at']);

            foreach ($fallback as $it) {
                $items[] = (object) [
                    'id' => $it->id,
                    'codigo' => $it->codigo,
                    'codigo_live' => null,
                    'nome_do_produto' => $it->nome_do_produto,
                    'descricao' => $it->descricao,
                    'tamanho' => $it->tamanho,
                    'cor' => $it->cor,
                    'preco' => $it->preco,
                    'custo' => $it->custo,
                    'created_at' => $it->created_at,
                ];
            }
        }

        $formatted = array_values(array_map(function($it) {
            $desc = $it->descricao ?: $it->nome_do_produto;
            $precoFloat = (float) ($it->preco ?? 0);
            $custoFloat = (float) ($it->custo ?? 0);
            $comissaoPerc = 10;
            if ($precoFloat > 0 && $custoFloat > 0 && $custoFloat < $precoFloat) {
                $comissaoPerc = round((($precoFloat - $custoFloat) / $precoFloat) * 100, 1);
            }
            return [
                'id' => $it->id,
                'codigo' => $it->codigo,
                'codigo_live' => $it->codigo_live ?? null,
                'descricao' => $desc,
                'tamanho' => $it->tamanho ?? '',
                'cor' => $it->cor ?? '',
                'preco' => $precoFloat,
                'preco_fmt' => number_format($precoFloat, 2, ',', '.'),
                'custo' => $custoFloat,
                'custo_fmt' => number_format($custoFloat, 2, ',', '.'),
                'comissao_perc' => $comissaoPerc,
            ];
        }, $items));

        return response()->json([
            'success' => true,
            'items' => $formatted
        ]);
    }

    /**
     * Atualização Rápida de Informações Básicas do Produto direto do Chat da Transmissão
     */
    public function quickUpdateProduct(Request $request)
    {
        $request->validate([
            'nome' => 'required|string|max:255',
            'preco' => 'required',
            'item_id' => 'nullable',
            'code' => 'nullable|string',
            'novo_codigo' => 'nullable|string|max:50',
            'tamanho' => 'nullable|string|max:50',
            'cor' => 'nullable|string|max:50',
            'marca' => 'nullable|string|max:100',
            'estado' => 'nullable|string|max:50',
            'live_id' => 'nullable|integer',
            'codigo_live' => 'nullable|string|max:50',
        ], [
            'nome.required' => 'Informe a descrição/nome do produto.',
            'preco.required' => 'Informe o preço de venda.',
        ]);

        try {
            DB::beginTransaction();

            $liveId = $request->filled('live_id') ? (int)$request->input('live_id') : null;
            $itemId = $request->filled('item_id') ? (int)$request->input('item_id') : null;
            $code = $request->filled('code') ? trim((string)$request->input('code')) : null;

            $liveBrechoId = 1;
            $live = null;
            if ($liveId) {
                $live = Live::find($liveId);
                $liveBrechoId = $live ? ($live->brecho_id ?: 1) : 1;
            }

            $item = null;
            if ($itemId) {
                $item = Item::find($itemId);
            }

            // 1. Tenta buscar por código ou SKU
            if (!$item && $code) {
                $cleanCode = ltrim($code, '#');
                $cleanCode = trim($cleanCode);

                $item = Item::where(function ($q) use ($liveBrechoId) {
                        $q->where('brecho_id', $liveBrechoId)
                          ->orWhereNull('brecho_id');
                    })
                    ->where(function ($q) use ($code, $cleanCode) {
                        $q->where('codigo', $code)
                          ->orWhere('codigo', $cleanCode)
                          ->orWhere('codigo', mb_strtoupper($code, 'UTF-8'))
                          ->orWhere('codigo', mb_strtoupper($cleanCode, 'UTF-8'))
                          ->orWhere('codigo', mb_strtolower($code, 'UTF-8'))
                          ->orWhere('codigo', mb_strtolower($cleanCode, 'UTF-8'))
                          ->orWhere('id', is_numeric($code) ? (int)$code : (is_numeric($cleanCode) ? (int)$cleanCode : -1));
                    })
                    ->first();
            }

            // 2. Tenta buscar por codigo_live na tabela live_items
            if (!$item && $liveId && Schema::hasTable('live_items')) {
                $codigoLive = $request->filled('codigo_live') ? trim((string)$request->input('codigo_live')) : null;
                $searchTerms = array_unique(array_filter([$codigoLive, $code, $itemId]));
                foreach ($searchTerms as $term) {
                    $cleanTerm = ltrim(trim((string)$term), '#');
                    $liveItemRow = DB::table('live_items')
                        ->where('live_id', $liveId)
                        ->where(function($q) use ($term, $cleanTerm) {
                            $q->where('codigo_live', $term)
                              ->orWhere('codigo_live', $cleanTerm);
                        })
                        ->first();

                    if ($liveItemRow && $liveItemRow->item_id) {
                        $item = Item::find($liveItemRow->item_id);
                        if ($item) break;
                    }
                }
            }

            if (!$item) {
                return response()->json([
                    'success' => false,
                    'message' => 'Item não encontrado para atualização.'
                ], 404);
            }

            // Atualiza campos básicos
            $nome = trim($request->input('nome'));
            $item->nome_do_produto = $nome;
            $item->descricao = $nome;
            $item->tamanho = trim($request->input('tamanho') ?: '') ?: null;
            $item->cor = trim($request->input('cor') ?: '') ?: null;
            $item->marca = trim($request->input('marca') ?: '') ?: null;
            if ($request->filled('estado')) {
                $item->estado = trim($request->input('estado'));
            }

            // Preço
            $precoRaw = $request->input('preco');
            $cleanPrice = preg_replace('/[^0-9,\.]/', '', (string)$precoRaw);
            $cleanPrice = str_replace(',', '.', $cleanPrice);
            $newPrice = (float) $cleanPrice;
            if ($newPrice >= 0) {
                $item->preco = $newPrice;
            }

            // Código / SKU (se alterado)
            if ($request->filled('novo_codigo')) {
                $novoCod = trim((string)$request->input('novo_codigo'));
                $novoCod = ltrim($novoCod, '#');
                if (!empty($novoCod) && $novoCod !== $item->codigo) {
                    $existeOutro = Item::where('codigo', $novoCod)
                        ->where('id', '!=', $item->id)
                        ->where('brecho_id', $item->brecho_id)
                        ->exists();
                    if ($existeOutro) {
                        return response()->json([
                            'success' => false,
                            'message' => "Já existe outro produto cadastrado com o código/SKU '{$novoCod}'."
                        ], 422);
                    }
                    $item->codigo = $novoCod;
                }
            }

            $item->save();

            // Atualiza preço em sacolinhas ativas (sem preço manual) da peça
            if ($newPrice >= 0) {
                $sacolinhaPrice = $newPrice;
                if ($live && $live->tipo_live === 'precinho') {
                    $sacolinhaPrice = round($newPrice * 0.5, 2);
                }

                Sacolinhas::withoutGlobalScopes()
                    ->where('item_id', $item->id)
                    ->where('status', '!=', 'pedido')
                    ->where(function ($q) {
                        $q->where('preco_manual', false)->orWhereNull('preco_manual');
                    })
                    ->update([
                        'price' => $sacolinhaPrice,
                        'updated_at' => now()
                    ]);
            }

            // Atualiza ou vincula o codigo_live se fornecido
            $codigoLiveResult = null;
            if ($liveId && $request->has('codigo_live') && Schema::hasTable('live_items')) {
                $cleanLiveCode = ltrim(trim($request->input('codigo_live') ?: ''), '#');
                if ($cleanLiveCode !== '') {
                    DB::table('live_items')->updateOrInsert(
                        ['live_id' => $liveId, 'item_id' => $item->id],
                        ['codigo_live' => $cleanLiveCode, 'updated_at' => now()]
                    );
                    $codigoLiveResult = $cleanLiveCode;
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Informações da peça #{$item->codigo} atualizadas com sucesso!",
                'item' => [
                    'id' => $item->id,
                    'codigo' => $item->codigo,
                    'sku' => $item->codigo,
                    'nome' => $item->nome_do_produto,
                    'name' => $item->nome_do_produto,
                    'descricao' => $item->descricao,
                    'description' => $item->descricao,
                    'tamanho' => $item->tamanho ?? '',
                    'cor' => $item->cor ?? '',
                    'marca' => $item->marca ?? '',
                    'estado' => $item->estado ?? '',
                    'preco' => (float)$item->preco,
                    'formatted_price' => 'R$ ' . number_format((float)$item->preco, 2, ',', '.'),
                    'codigo_live' => $codigoLiveResult
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("[LiveChat] Erro ao atualizar informações do produto: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erro ao atualizar produto: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Gera o Relatório Executivo / Dashboard em PDF da Live
     */
    public function generateLivePdfReport($liveId)
    {
        $live = Live::with(['brecho'])->findOrFail($liveId);

        // 1. Buscar todas as sacolinhas geradas nesta live (vendas)
        $sacolinhas = Sacolinhas::withoutGlobalScopes()
            ->where('live_id', $liveId)
            ->where('status', '!=', 'pedido')
            ->with(['item', 'user.socialHandles'])
            ->orderBy('id', 'asc')
            ->get();

        // 2. Mapear códigos sequenciais da live se existirem em live_items
        $liveItemsSeq = [];
        if (Schema::hasTable('live_items')) {
            $liveItemsSeq = DB::table('live_items')
                ->where('live_id', $liveId)
                ->pluck('codigo_live', 'item_id')
                ->toArray();
        }

        // 3. Totais Financeiros e Métricas
        $totalPecas = 0;
        $faturamentoBruto = 0.0;
        $totalCusto = 0.0;

        $itensDetalhados = [];
        $clientesMap = [];

        foreach ($sacolinhas as $sacola) {
            $item = $sacola->item;
            $user = $sacola->user;
            $qtd = (int) ($sacola->quantity ?: 1);
            $precoUnit = (float) ($sacola->price ?: ($item ? $item->preco : 0));
            $custoUnit = (float) ($item && $item->custo > 0 ? $item->custo : round($precoUnit * 0.9, 2)); // Fallback 90% repasse (10% comissão) se custo não setado
            
            $subtotalVenda = $precoUnit * $qtd;
            $subtotalCusto = $custoUnit * $qtd;

            $totalPecas += $qtd;
            $faturamentoBruto += $subtotalVenda;
            $totalCusto += $subtotalCusto;

            $userId = $sacola->user_id;
            $userName = $user ? $user->name : ($sacola->buyer_name ?: 'Cliente Avulsa');
            $userHandles = $user ? $user->getHandlesByPlatform() : ['instagram' => [], 'tiktok' => [], 'youtube' => []];
            $userInsta = $user ? ($user->instagram ?: ($userHandles['instagram'][0] ?? null)) : null;
            $userTiktok = $user ? ($user->tiktok ?: ($userHandles['tiktok'][0] ?? null)) : null;
            $userYoutube = $user ? ($user->youtube ?: ($userHandles['youtube'][0] ?? null)) : null;
            $userWhats = $user ? ($user->whatsapp ?: $user->phone) : null;
            $userApelido = $user ? $user->apelido : null;

            // Agrupamento por cliente
            if (!isset($clientesMap[$userId])) {
                $clientesMap[$userId] = [
                    'user_id' => $userId,
                    'nome' => $userName,
                    'apelido' => $userApelido,
                    'instagram' => $userInsta,
                    'instagrams' => $userHandles['instagram'] ?? ($userInsta ? [$userInsta] : []),
                    'tiktok' => $userTiktok,
                    'tiktoks' => $userHandles['tiktok'] ?? ($userTiktok ? [$userTiktok] : []),
                    'youtube' => $userYoutube,
                    'youtubes' => $userHandles['youtube'] ?? ($userYoutube ? [$userYoutube] : []),
                    'whatsapp' => $userWhats,
                    'quantidade' => 0,
                    'total_valor' => 0.0,
                ];
            }
            $clientesMap[$userId]['quantidade'] += $qtd;
            $clientesMap[$userId]['total_valor'] += $subtotalVenda;

            $codigoLive = $liveItemsSeq[$sacola->item_id] ?? null;

            $itensDetalhados[] = [
                'codigo' => $item ? $item->codigo : "ITEM-{$sacola->item_id}",
                'codigo_live' => $codigoLive,
                'nome' => $item ? $item->nome_do_produto : 'Produto da Live',
                'descricao' => $item ? $item->descricao : '',
                'tamanho' => $item ? $item->tamanho : '',
                'cor' => $item ? $item->cor : '',
                'preco_venda' => $precoUnit,
                'preco_custo' => $custoUnit,
                'quantidade' => $qtd,
                'comprador_nome' => $userName,
                'comprador_social' => $userInsta ?: ($userYoutube ?: ($userTiktok ?: '')),
            ];
        }

        $totalComissao = max(0, $faturamentoBruto - $totalCusto);
        $totalClientes = count($clientesMap);
        $ticketPeca = $totalPecas > 0 ? ($faturamentoBruto / $totalPecas) : 0.0;
        $ticketCliente = $totalClientes > 0 ? ($faturamentoBruto / $totalClientes) : 0.0;

        // Total de mensagens no chat e divisão por canais de transmissão
        $totalMensagens = LiveMessage::where('live_id', $liveId)->count();
        $msgsInsta = LiveMessage::where('live_id', $liveId)->where('plataforma', 'instagram')->count();
        $msgsTiktok = LiveMessage::where('live_id', $liveId)->where('plataforma', 'tiktok')->count();
        $msgsYoutube = LiveMessage::where('live_id', $liveId)->where('plataforma', 'youtube')->count();

        $msgsMinhaMania = LiveMessage::where('live_id', $liveId)
            ->where(function($q) {
                $q->whereNull('host_account')
                  ->orWhere('host_account', '')
                  ->orWhereIn('host_account', ['minhamania', '_minhamania', 'de_minha_mania']);
            })->count();
        $msgsParceiro = max(0, $totalMensagens - $msgsMinhaMania);
        $topHostAccount = LiveMessage::where('live_id', $liveId)
            ->whereNotNull('host_account')
            ->whereNotIn('host_account', ['minhamania', '_minhamania', 'de_minha_mania', ''])
            ->value('host_account') ?: null;

        $clientesAgrupados = array_values($clientesMap);
        usort($clientesAgrupados, fn($a, $b) => $b['total_valor'] <=> $a['total_valor']);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.lives.relatorio_pdf', compact(
            'live',
            'totalPecas',
            'faturamentoBruto',
            'totalCusto',
            'totalComissao',
            'totalClientes',
            'ticketPeca',
            'ticketCliente',
            'totalMensagens',
            'msgsInsta',
            'msgsTiktok',
            'msgsYoutube',
            'msgsMinhaMania',
            'msgsParceiro',
            'topHostAccount',
            'clientesAgrupados',
            'itensDetalhados'
        ));

        $pdf->setPaper('a4', 'portrait');

        $dataLive = $live->data ? $live->data->format('Y-m-d') : date('Y-m-d');
        return $pdf->stream("relatorio-live-{$live->id}-{$dataLive}.pdf");
    }
}
