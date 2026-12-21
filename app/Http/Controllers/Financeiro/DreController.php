<?php

namespace App\Http\Controllers\Financeiro;

use App\Http\Controllers\Controller;
use App\Models\ClassificacaoFinanceira;
use App\Models\Lancamento;
use App\Models\Pedido;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DreController extends Controller
{
    public function index(Request $request)
    {
        $periodo = $request->filled('periodo')
            ? Carbon::createFromFormat('Y-m', $request->periodo)->startOfMonth()
            : Carbon::now()->startOfMonth();

        $inicio = $periodo->copy()->startOfMonth();
        $fim    = $periodo->copy()->endOfMonth();

        // 1. RECEITA BRUTA
        // Faturamento comercial vindo de pedidos válidos (Minha Mania)
        $receitaVendas = (float) Pedido::whereNotIn('status_pedido', ['cancelado', 'rascunho'])
            ->where(function ($q) {
                $q->where('brecho_id', 1)->orWhereNull('brecho_id');
            })
            ->whereBetween('data_pedido', [$inicio->toDateTimeString(), $fim->toDateTimeString()])
            ->sum('valor_total');

        // Outras receitas operacionais (ex: Clube Mania, vendas avulsas — inclui referencia_tipo NULL, exclui pedidos, recargas de carteira, transferências e empréstimos)
        $outrasReceitas = (float) Lancamento::where('tipo', 'receita')
            ->where('status', '!=', 'cancelado')
            ->where(function ($q) {
                $q->whereNull('referencia_tipo')
                  ->orWhere('referencia_tipo', '!=', 'pedido');
            })
            ->whereNotIn('classificacao_financeira_id', [84]) // Ignora recargas de carteira
            ->whereDoesntHave('classificacaoFinanceira', function ($q) {
                $q->whereIn('nome', ['Transferência entre Contas', 'Entrada de Empréstimo / Financiamento'])
                  ->orWhere('nome', 'like', '%Empréstimo%')
                  ->orWhere('nome', 'like', '%Emprestimo%');
            })
            ->whereBetween('data_emissao', [$inicio->toDateString(), $fim->toDateString()])
            ->sum('valor_total');

        $receitaBruta = $receitaVendas + $outrasReceitas;

        // 2. DEDUÇÕES DA RECEITA BRUTA
        // Descontos aplicados nos pedidos
        $descontosConcedidos = (float) Pedido::whereNotIn('status_pedido', ['cancelado', 'rascunho'])
            ->where(function ($q) {
                $q->where('brecho_id', 1)->orWhereNull('brecho_id');
            })
            ->whereBetween('data_pedido', [$inicio->toDateTimeString(), $fim->toDateTimeString()])
            ->sum('valor_desconto');

        // Devoluções de Vendas (lançamentos classificados sob a categoria 81)
        $devolucoesVendas = (float) Lancamento::where('tipo', 'despesa')
            ->where('status', '!=', 'cancelado')
            ->where('classificacao_financeira_id', 81)
            ->whereBetween('data_emissao', [$inicio->toDateString(), $fim->toDateString()])
            ->sum('valor_total');

        $totalDeducoes = $descontosConcedidos + $devolucoesVendas;

        // 3. RECEITA LÍQUIDA
        $receitaLiquida = $receitaBruta - $totalDeducoes;

        // 4. CUSTO DAS MERCADORIAS VENDIDAS (CMV)
        // Usa custo real quando cadastrado; para peças sem custo (<= 0), estima 60% do preço de venda sem alterar o BD
        $cmvRow = DB::table('pedidos')
            ->join('items_pedido', 'pedidos.id', '=', 'items_pedido.pedido_id')
            ->join('items', 'items_pedido.item_id', '=', 'items.id')
            ->whereNotIn('pedidos.status_pedido', ['cancelado', 'rascunho'])
            ->where(function ($q) {
                $q->where('pedidos.brecho_id', 1)->orWhereNull('pedidos.brecho_id');
            })
            ->where('items_pedido.status_item', '!=', 'devolvido')
            ->whereBetween('pedidos.data_pedido', [$inicio->toDateTimeString(), $fim->toDateTimeString()])
            ->selectRaw("
                COALESCE(SUM(CASE WHEN COALESCE(items.custo, 0) > 0 THEN items_pedido.quantidade * items.custo ELSE 0 END), 0) as cmv_real,
                COALESCE(SUM(CASE WHEN COALESCE(items.custo, 0) <= 0 THEN items_pedido.quantidade * COALESCE(items_pedido.preco_unitario, 0) * 0.60 ELSE 0 END), 0) as cmv_estimado,
                SUM(CASE WHEN COALESCE(items.custo, 0) > 0 THEN items_pedido.quantidade ELSE 0 END) as qtd_com_custo,
                SUM(CASE WHEN COALESCE(items.custo, 0) <= 0 THEN items_pedido.quantidade ELSE 0 END) as qtd_sem_custo
            ")
            ->first();

        $cmvReal       = round((float) ($cmvRow->cmv_real ?? 0), 2);
        $cmvEstimado   = round((float) ($cmvRow->cmv_estimado ?? 0), 2);
        $cmvQtdReal    = (int) ($cmvRow->qtd_com_custo ?? 0);
        $cmvQtdSemCusto = (int) ($cmvRow->qtd_sem_custo ?? 0);
        $cmv           = round($cmvReal + $cmvEstimado, 2);

        // 5. LUCRO BRUTO
        $lucroBruto = $receitaLiquida - $cmv;

        // 6. DESPESAS OPERACIONAIS
        // Exclui: Estoque/Fornecedor [19], Devoluções [81], Pagto Empréstimo Principal [39], Créditos internos de carteira (carteira_credito), Transferências e Cancelados
        $lancamentosDespesas = Lancamento::with('classificacaoFinanceira')
            ->where('tipo', 'despesa')
            ->where('status', '!=', 'cancelado')
            ->where(function ($q) {
                $q->whereNull('referencia_tipo')
                  ->orWhere('referencia_tipo', '!=', 'carteira_credito');
            })
            ->whereNotIn('classificacao_financeira_id', [19, 39, 81])
            ->whereDoesntHave('classificacaoFinanceira', function ($q) {
                $q->where('nome', 'Transferência entre Contas');
            })
            ->whereBetween('data_emissao', [$inicio->toDateString(), $fim->toDateString()])
            ->get();

        // Agrupar despesas pelas categorias pai de nível 1
        $despesasPorCategoria = [];
        $totalDespesasOperacionais = 0.0;

        foreach ($lancamentosDespesas as $l) {
            $class = $l->classificacaoFinanceira;
            if ($class) {
                // Encontrar o pai de nível 1 (ex: código_contabil como 2.04, 2.05, etc.)
                $parentName = $this->getNomeCategoriaNivelUm($class);
                if (!isset($despesasPorCategoria[$parentName])) {
                    $despesasPorCategoria[$parentName] = 0.0;
                }
                $despesasPorCategoria[$parentName] += (float) $l->valor_total;
                $totalDespesasOperacionais += (float) $l->valor_total;
            }
        }

        // Ordenar as despesas por valor decrescente
        arsort($despesasPorCategoria);

        // 7. LUCRO LÍQUIDO DO EXERCÍCIO (LLE)
        $lucroLiquido = $lucroBruto - $totalDespesasOperacionais;

        // Indicadores percentuais
        $margemBrutaPercentual = $receitaLiquida > 0 ? round(($lucroBruto / $receitaLiquida) * 100, 1) : 0;
        $margemLiquidaPercentual = $receitaLiquida > 0 ? round(($lucroLiquido / $receitaLiquida) * 100, 1) : 0;

        return view('admin.financeiro.dre', compact(
            'periodo',
            'receitaVendas',
            'outrasReceitas',
            'receitaBruta',
            'descontosConcedidos',
            'devolucoesVendas',
            'totalDeducoes',
            'receitaLiquida',
            'cmv',
            'cmvReal',
            'cmvEstimado',
            'cmvQtdReal',
            'cmvQtdSemCusto',
            'lucroBruto',
            'despesasPorCategoria',
            'totalDespesasOperacionais',
            'lucroLiquido',
            'margemBrutaPercentual',
            'margemLiquidaPercentual'
        ));
    }

    /**
     * Retorna o nome da categoria pai de primeiro nível (ex: 2.04 Administrativo)
     */
    private function getNomeCategoriaNivelUm(ClassificacaoFinanceira $class)
    {
        $codigo = $class->codigo_contabil;
        $partes = explode('.', $codigo);

        // Se tiver mais de 2 níveis (ex: 2.04.01), busca o pai do código 2.XX
        if (count($partes) > 2) {
            $codigoPai = $partes[0] . '.' . $partes[1];
            $pai = ClassificacaoFinanceira::where('codigo_contabil', $codigoPai)->first();
            return $pai ? $pai->nome : 'Outras Despesas Operacionais';
        }

        return $class->nome;
    }
}
