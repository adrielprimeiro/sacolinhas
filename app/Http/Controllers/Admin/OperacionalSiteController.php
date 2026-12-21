<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OperacionalSiteController extends Controller
{
    private function guardMatriz(): void
    {
        $u = auth()->user();
        if ($u && method_exists($u, 'isBrechoParceiro') && $u->isBrechoParceiro()) {
            abort(403, 'Recurso exclusivo da Matriz (Minha Mania).');
        }
    }

    public function index(Request $request)
    {
        $this->guardMatriz();

        $tab = in_array($request->query('tab'), ['separar', 'enviar'], true)
            ? (string) $request->query('tab')
            : 'separar';
        $statusSep = in_array($request->query('status_sep'), ['pendentes', 'separados', 'todos'], true)
            ? (string) $request->query('status_sep')
            : 'pendentes';
        $statusEnv = in_array($request->query('status_env'), ['pendentes', 'embalados', 'todos'], true)
            ? (string) $request->query('status_env')
            : 'pendentes';
        $q = trim((string) $request->query('q', ''));

        // ============================================================
        // KPIs GERAIS (sempre calculados sobre a fila real da Matriz)
        // ============================================================
        $kpiSitePendentes = (int) DB::table('sacolinhas as s')
            ->where('s.status', '!=', 'pedido')
            ->where('s.live_id', 1)
            ->whereNull('s.separado_em')
            ->where(function ($w) {
                $w->where('s.brecho_id', 1)->orWhereNull('s.brecho_id');
            })
            ->count();

        $kpiSiteClientes = (int) DB::table('sacolinhas as s')
            ->where('s.status', '!=', 'pedido')
            ->where('s.live_id', 1)
            ->whereNull('s.separado_em')
            ->where(function ($w) {
                $w->where('s.brecho_id', 1)->orWhereNull('s.brecho_id');
            })
            ->distinct('s.user_id')
            ->count('s.user_id');

        $pedidosBase = DB::table('pedidos as p')
            ->where(function ($w) {
                $w->where('p.brecho_id', 1)->orWhereNull('p.brecho_id');
            })
            ->whereNotIn(DB::raw('LOWER(COALESCE(p.status_pedido, ""))'), ['cancelado', 'entregue', 'concluido', 'enviado'])
            ->whereNull('p.data_envio')
            ->where('p.created_at', '>=', now()->subDays(60));

        $kpiPedidosEnviar = (int) (clone $pedidosBase)->count();
        $kpiSemEtiqueta = (int) (clone $pedidosBase)
            ->where(function ($w) {
                $w->whereNull('p.codigo_rastreamento')->orWhere('p.codigo_rastreamento', '');
            })
            ->count();

        // ============================================================
        // ABA 1: PEÇAS DO SITE PARA SEPARAR NA SACOLINHA
        // ============================================================
        $siteQuery = DB::table('sacolinhas as s')
            ->join('items as i', 'i.id', '=', 's.item_id')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('users as sep', 'sep.id', '=', 's.separado_por')
            ->where('s.status', '!=', 'pedido')
            ->where('s.live_id', 1)
            ->where(function ($w) {
                $w->where('s.brecho_id', 1)->orWhereNull('s.brecho_id');
            });

        if ($statusSep === 'pendentes') {
            $siteQuery->whereNull('s.separado_em');
        } elseif ($statusSep === 'separados') {
            $siteQuery->whereNotNull('s.separado_em');
        }

        if ($q !== '' && $tab === 'separar') {
            $like = '%' . $q . '%';
            $siteQuery->where(function ($w) use ($like) {
                $w->where('u.name', 'like', $like)
                  ->orWhere('i.codigo', 'like', $like)
                  ->orWhere('i.nome_do_produto', 'like', $like)
                  ->orWhere('i.localizacao', 'like', $like);
            });
        }

        $siteItens = $siteQuery
            ->orderByRaw('CASE WHEN s.separado_em IS NULL THEN 0 ELSE 1 END ASC')
            ->orderByDesc('s.add_at')
            ->limit(150)
            ->get([
                's.id as sacolinha_id',
                's.user_id',
                's.item_id',
                's.quantity',
                's.price',
                's.add_at',
                's.status as sacolinha_status',
                's.separado_em',
                'sep.name as separado_por_nome',
                'u.name as cliente_nome',
                'u.whatsapp as cliente_whatsapp',
                'i.codigo',
                'i.nome_do_produto',
                'i.marca',
                'i.tamanho',
                'i.cor',
                'i.localizacao',
                'i.image',
            ]);

        // Enriquece situação financeira/clube de cada cliente da Aba 1
        $siteUserIds = $siteItens->pluck('user_id')->unique()->values()->all();
        $financeMap = [];
        if (!empty($siteUserIds)) {
            $totaisSacola = DB::table('sacolinhas')
                ->whereIn('user_id', $siteUserIds)
                ->where('status', '!=', 'pedido')
                ->where(function ($w) {
                    $w->where('brecho_id', 1)->orWhereNull('brecho_id');
                })
                ->groupBy('user_id')
                ->selectRaw('user_id, SUM(COALESCE(quantity,1) * COALESCE(price,0)) as total_sacola, SUM(COALESCE(quantity,1)) as qtd_sacola')
                ->get()
                ->keyBy('user_id');

            $clubeAtivos = DB::table('clube_assinaturas')
                ->whereIn('user_id', $siteUserIds)
                ->where('status', 'ativa')
                ->pluck('user_id')
                ->flip()
                ->all();

            foreach ($siteUserIds as $uid) {
                $saldo = (float) (DB::table('conta_corrente')
                    ->where('user_id', $uid)
                    ->orderByDesc('data_movimentacao')
                    ->orderByDesc('id')
                    ->value('saldo_atual') ?? 0);
                $tot = (float) ($totaisSacola[$uid]->total_sacola ?? 0);
                $falta = round(max(0.0, $tot - $saldo), 2);
                $financeMap[$uid] = [
                    'saldo'      => round($saldo, 2),
                    'total'      => round($tot, 2),
                    'qtd_sacola' => (int) ($totaisSacola[$uid]->qtd_sacola ?? 0),
                    'falta'      => $falta,
                    'quitada'    => ($tot > 0 && $falta <= 0.01),
                    'clube'      => isset($clubeAtivos[$uid]),
                ];
            }
        }

        // ============================================================
        // ABA 2: PEDIDOS FINALIZADOS PARA ENVIAR
        // ============================================================
        $pedQuery = DB::table('pedidos as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->leftJoin('users as emb', 'emb.id', '=', 'p.embalado_por')
            ->where(function ($w) {
                $w->where('p.brecho_id', 1)->orWhereNull('p.brecho_id');
            })
            ->whereNotIn(DB::raw('LOWER(COALESCE(p.status_pedido, ""))'), ['cancelado', 'entregue', 'concluido', 'enviado'])
            ->whereNull('p.data_envio')
            ->where('p.created_at', '>=', now()->subDays(60));

        if ($statusEnv === 'pendentes') {
            $pedQuery->whereNull('p.embalado_em');
        } elseif ($statusEnv === 'embalados') {
            $pedQuery->whereNotNull('p.embalado_em');
        }

        if ($q !== '' && $tab === 'enviar') {
            $like = '%' . $q . '%';
            $pedQuery->where(function ($w) use ($like) {
                $w->where('p.numero_pedido', 'like', $like)
                  ->orWhere('u.name', 'like', $like)
                  ->orWhere('p.codigo_rastreamento', 'like', $like)
                  ->orWhere('p.cidade_entrega', 'like', $like);
            });
        }

        $pedidos = $pedQuery
            ->orderByRaw('CASE WHEN p.embalado_em IS NULL THEN 0 ELSE 1 END ASC')
            ->orderByDesc('p.id')
            ->limit(80)
            ->get([
                'p.id',
                'p.numero_pedido',
                'p.user_id',
                'p.data_pedido',
                'p.created_at',
                'p.status_pedido',
                'p.status_pagamento',
                'p.valor_total',
                'p.valor_frete',
                'p.cep_entrega',
                'p.cidade_entrega',
                'p.estado_entrega',
                'p.codigo_rastreamento',
                'p.embalado_em',
                'emb.name as embalado_por_nome',
                'u.name as cliente_nome',
                'u.cidade as user_cidade',
                'u.estado as user_estado',
                'u.cep as user_cep',
            ]);

        $pedidoIds = $pedidos->pluck('id')->all();
        $itensPorPedido = [];
        if (!empty($pedidoIds)) {
            $rowsItens = DB::table('items_pedido as ip')
                ->join('items as i', 'i.id', '=', 'ip.item_id')
                ->whereIn('ip.pedido_id', $pedidoIds)
                ->orderBy('ip.id')
                ->get([
                    'ip.pedido_id',
                    'ip.quantidade',
                    'ip.preco_unitario',
                    'i.codigo',
                    'i.nome_do_produto',
                    'i.tamanho',
                    'i.marca',
                    'i.localizacao',
                    'i.image',
                ]);
            foreach ($rowsItens as $ri) {
                $itensPorPedido[$ri->pedido_id][] = $ri;
            }
        }

        return view('admin.operacional.index', compact(
            'tab',
            'statusSep',
            'statusEnv',
            'q',
            'kpiSitePendentes',
            'kpiSiteClientes',
            'kpiPedidosEnviar',
            'kpiSemEtiqueta',
            'siteItens',
            'financeMap',
            'pedidos',
            'itensPorPedido'
        ));
    }

    public function toggleSeparado(Request $request, int $sacolinhaId)
    {
        $this->guardMatriz();

        $row = DB::table('sacolinhas')
            ->where('id', $sacolinhaId)
            ->where(function ($w) {
                $w->where('brecho_id', 1)->orWhereNull('brecho_id');
            })
            ->first(['id', 'separado_em']);

        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Item da sacolinha não encontrado.'], 404);
        }

        $agoraSeparado = empty($row->separado_em);
        DB::table('sacolinhas')->where('id', $sacolinhaId)->update([
            'separado_em'  => $agoraSeparado ? now() : null,
            'separado_por' => $agoraSeparado ? auth()->id() : null,
            'updated_at'   => now(),
        ]);

        return response()->json([
            'success'      => true,
            'separado'     => $agoraSeparado,
            'separado_em'  => $agoraSeparado ? Carbon::now('America/Sao_Paulo')->format('d/m H:i') : null,
            'separado_por' => $agoraSeparado ? (auth()->user()->name ?? 'Equipe') : null,
        ]);
    }

    public function toggleEmbalado(Request $request, int $pedidoId)
    {
        $this->guardMatriz();

        $row = DB::table('pedidos')
            ->where('id', $pedidoId)
            ->where(function ($w) {
                $w->where('brecho_id', 1)->orWhereNull('brecho_id');
            })
            ->first(['id', 'embalado_em']);

        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Pedido não encontrado.'], 404);
        }

        $agoraEmbalado = empty($row->embalado_em);
        DB::table('pedidos')->where('id', $pedidoId)->update([
            'embalado_em'  => $agoraEmbalado ? now() : null,
            'embalado_por' => $agoraEmbalado ? auth()->id() : null,
            'updated_at'   => now(),
        ]);

        return response()->json([
            'success'      => true,
            'embalado'     => $agoraEmbalado,
            'embalado_em'  => $agoraEmbalado ? Carbon::now('America/Sao_Paulo')->format('d/m H:i') : null,
            'embalado_por' => $agoraEmbalado ? (auth()->user()->name ?? 'Equipe') : null,
        ]);
    }
}
