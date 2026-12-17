<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Live WhatsApp • Minha Mania</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <style>
        body { background: #f1f5f9; color: #0f172a; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        .top-bar { background: #ffffff; border-bottom: 1px solid #e2e8f0; }
        .kpi-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 14px 16px; height: 100%; box-shadow: 0 1px 3px rgba(15,23,42,.04); transition: transform .12s ease; }
        .kpi-card:hover { transform: translateY(-1px); }
        .kpi-label { font-size: .72rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; color: #475569; }
        .kpi-value { font-size: 1.75rem; font-weight: 800; line-height: 1.15; color: #0f172a; }
        .kpi-sub { font-size: .78rem; color: #64748b; margin-top: 3px; }
        .regua-strip { background: #ffffff; border: 1px solid #cbd5e1; border-radius: 12px; padding: 10px 14px; display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .regua-pill { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 999px; font-size: .78rem; font-weight: 700; }
        .table-container { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 16px; box-shadow: 0 2px 8px rgba(15,23,42,.04); }
        .filter-pill { border: 1px solid #cbd5e1; background: #ffffff; color: #1e293b; font-size: .8rem; font-weight: 700; padding: 5px 12px; border-radius: 999px; cursor: pointer; transition: all .12s ease; }
        .filter-pill:hover { background: #f8fafc; border-color: #94a3b8; }
        .filter-pill.active { background: #0f172a; color: #ffffff; border-color: #0f172a; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace; }
        .chip { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 6px; font-size: .74rem; font-weight: 700; line-height: 1.4; }
        .msg-preview { font-size: .8rem; color: #334155; max-width: 220px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .human-bubble { background: #f8fafc; border: 1px solid #e2e8f0; border-left: 3px solid #6366f1; border-radius: 6px; padding: 4px 8px; font-size: .78rem; color: #1e293b; max-width: 240px; }
        .table > thead > tr > th { font-size: .74rem; text-transform: uppercase; letter-spacing: .04em; color: #475569; background: #f8fafc; border-bottom: 1px solid #cbd5e1; white-space: nowrap; }
        .table > tbody > tr > td { vertical-align: middle; font-size: .86rem; color: #0f172a; border-color: #f1f5f9; }
        .row-priority-equipe { background-color: #fffbeb !important; }
        .row-priority-sem-envio { background-color: #fef2f2 !important; }
    </style>
</head>
<body>

<div class="top-bar py-3 mb-4">
    <div class="container-fluid px-3 px-lg-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div class="d-flex flex-wrap align-items-center gap-3">
                <div>
                    <div class="d-flex align-items-center gap-2">
                        <h4 class="mb-0 fw-bold text-dark">
                            <i class="bi bi-whatsapp text-success me-1"></i>
                            Dashboard - Live #<span class="mono" id="liveIdLabel">{{ (int) $liveId }}</span>
                        </h4>
                        <span class="chip" style="background:#dcfce7;color:#166534;border:1px solid #86efac;">
                            <i class="bi bi-patch-check-fill"></i> Meta Direto • +55 48 8869-6081
                        </span>
                    </div>
                    <small class="text-secondary" id="liveSubtitle">Acompanhamento em tempo real dos 5 fluxos de fechamento e Régua 24h</small>
                </div>

                <div>
                    <select id="liveSelector" class="form-select form-select-sm fw-semibold" style="min-width: 210px; background:#ffffff; color:#0f172a; border-color:#cbd5e1;" onchange="changeLive(this.value)">
                        @foreach(($recentLives ?? []) as $lv)
                            <option value="{{ $lv->id }}" {{ (int)$lv->id === (int)$liveId ? 'selected' : '' }}>
                                Live #{{ $lv->id }} — {{ $lv->data ? \Carbon\Carbon::parse($lv->data)->format('d/m/Y') : '' }} ({{ $lv->tipo_live ?? 'live' }}){{ (int)$lv->ativo === 1 && empty($lv->encerrada_em) ? ' • AO VIVO' : '' }}
                            </option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <a href="{{ url('/admin/sacolinhas') }}" class="btn btn-sm fw-semibold" style="background:#f8fafc;color:#1e293b;border:1px solid #cbd5e1;">
                    <i class="bi bi-bag-check me-1"></i> Sacolinhas
                </a>
                <a href="{{ url('/admin/chat') }}" class="btn btn-sm fw-semibold" style="background:#ecfdf5;color:#065f46;border:1px solid #6ee7b7;">
                    <i class="bi bi-chat-dots-fill me-1"></i> Chat WhatsApp
                </a>
                <button class="btn btn-sm fw-bold" style="background:#0f172a;color:#ffffff;" onclick="loadStats()" id="refreshBtn">
                    <span class="spinner-border spinner-border-sm d-none me-1" role="status"></span>
                    <i class="bi bi-arrow-clockwise me-1" id="refreshIcon"></i> Atualizar
                </button>
                <small class="text-secondary mono ms-1" id="lastUpdatedLabel"></small>
            </div>
        </div>
    </div>
</div>

<div class="container-fluid px-3 px-lg-4 pb-5">

    <!-- 6 KPI CARDS DO FUNIL -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-md-4 col-xl-2">
            <div class="kpi-card" style="border-top: 4px solid #334155;">
                <div class="kpi-label">Sacolinhas na Live</div>
                <div class="kpi-value" id="kpiTotalClientes">0</div>
                <div class="kpi-sub" id="kpiTotalValor">0 peças • R$ 0,00</div>
            </div>
        </div>

        <div class="col-6 col-md-4 col-xl-2">
            <div class="kpi-card" style="border-top: 4px solid #16a34a;">
                <div class="kpi-label">Etapa 1 Entregues</div>
                <div class="kpi-value text-success" id="kpiEntregues">0</div>
                <div class="kpi-sub" id="kpiEntreguesSub">0 enviados • 0 lidos</div>
            </div>
        </div>

        <div class="col-6 col-md-4 col-xl-2">
            <div class="kpi-card" style="border-top: 4px solid #2563eb;">
                <div class="kpi-label">Clicaram "Ver Resumo"</div>
                <div class="kpi-value text-primary" id="kpiRespondidas">0</div>
                <div class="kpi-sub" id="kpiRespondidasSub">0% de abertura</div>
            </div>
        </div>

        <div class="col-6 col-md-4 col-xl-2">
            <div class="kpi-card" style="border-top: 4px solid #0d9488;">
                <div class="kpi-label">Ação / Comprovante</div>
                <div class="kpi-value" style="color:#0f766e;" id="kpiAcao">0</div>
                <div class="kpi-sub" id="kpiAcaoSub">0 comprovante(s)</div>
            </div>
        </div>

        <div class="col-6 col-md-4 col-xl-2">
            <div class="kpi-card" style="border-top: 4px solid #d97706;">
                <div class="kpi-label">Pediram Equipe</div>
                <div class="kpi-value" style="color:#b45309;" id="kpiEquipe">0</div>
                <div class="kpi-sub">Ajustes / dúvidas</div>
            </div>
        </div>

        <div class="col-6 col-md-4 col-xl-2">
            <div class="kpi-card" style="border-top: 4px solid #dc2626;">
                <div class="kpi-label">Falhas / Sem Envio</div>
                <div class="kpi-value text-danger" id="kpiFalhasSemEnvio">0</div>
                <div class="kpi-sub" id="kpiFalhasSub">0 falhas • 0 sem envio</div>
            </div>
        </div>
    </div>

    <!-- FAIXA RÉGUA 24H -->
    <div class="regua-strip mb-3">
        <span class="regua-pill" style="background:#0f172a;color:#ffffff;">
            <i class="bi bi-alarm-fill"></i> Régua 24h
        </span>
        <span class="regua-pill" style="background:#f1f5f9;color:#1e293b;border:1px solid #cbd5e1;">
            Acompanhando: <span id="reguaActive">0</span>
        </span>
        <span class="regua-pill" style="background:#dbeafe;color:#1e40af;border:1px solid #93c5fd;">
            Lembretes enviados: <span id="reguaReminders">0</span>
        </span>
        <span class="regua-pill" style="background:#dcfce7;color:#166534;border:1px solid #86efac;">
            Protegidas (travas): <span id="reguaProtected">0</span>
        </span>
        <span class="regua-pill" style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;">
            Não vou ficar: <span id="reguaDeclined">0</span>
        </span>
        <span class="regua-pill" style="background:#fef3c7;color:#92400e;border:1px solid #fcd34d;">
            Vencidas &gt;24h: <span id="reguaExpired">0</span>
        </span>
    </div>

    <!-- TABELA DE CLIENTES -->
    <div class="table-container">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div class="d-flex flex-wrap align-items-center gap-1" id="filterPills">
                <button type="button" class="filter-pill active" data-filter="all" onclick="setFilter('all')">
                    Todas (<span id="cntAll">0</span>)
                </button>
                <button type="button" class="filter-pill" data-filter="sem_envio" onclick="setFilter('sem_envio')">
                    Sem envio / Falha (<span id="cntSemEnvio">0</span>)
                </button>
                <button type="button" class="filter-pill" data-filter="equipe" onclick="setFilter('equipe')">
                    Pediu Equipe (<span id="cntEquipe">0</span>)
                </button>
                <button type="button" class="filter-pill" data-filter="comprovante" onclick="setFilter('comprovante')">
                    Comprovante (<span id="cntComprovante">0</span>)
                </button>
                <button type="button" class="filter-pill" data-filter="abriu" onclick="setFilter('abriu')">
                    Abriram Resumo (<span id="cntAbriu">0</span>)
                </button>
                <button type="button" class="filter-pill" data-filter="sem_resposta" onclick="setFilter('sem_resposta')">
                    Sem resposta (<span id="cntSemResposta">0</span>)
                </button>
            </div>

            <div class="input-group input-group-sm" style="max-width: 260px;">
                <span class="input-group-text bg-white border-end-0 text-secondary"><i class="bi bi-search"></i></span>
                <input type="text" id="searchInput" class="form-control border-start-0" placeholder="Buscar cliente ou WhatsApp..." oninput="renderTable()" style="color:#0f172a;">
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Cliente / Sacolinha</th>
                        <th>WhatsApp</th>
                        <th>Etapa 1 (Template)</th>
                        <th>Etapa 2 (PDF + Resumo)</th>
                        <th>Decisão / Última Mensagem</th>
                        <th>Régua 24h</th>
                        <th class="text-end">Ações</th>
                    </tr>
                </thead>
                <tbody id="tbody">
                    <tr>
                        <td colspan="7" class="text-center text-secondary py-4">Carregando dados da live...</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
let CURRENT_LIVE_ID = {{ (int) ($liveId ?? 0) }};
let ALL_ROWS = [];
let ACTIVE_FILTER = 'all';
let autoRefreshInterval = null;

function changeLive(newLiveId) {
    CURRENT_LIVE_ID = parseInt(newLiveId, 10) || 0;
    const url = new URL(window.location.href);
    url.searchParams.set('live_id', CURRENT_LIVE_ID);
    window.history.replaceState({}, '', url.toString());
    loadStats();
}

function setFilter(filterKey) {
    ACTIVE_FILTER = filterKey;
    document.querySelectorAll('#filterPills .filter-pill').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.filter === filterKey);
    });
    renderTable();
}

function formatMoney(v) {
    return 'R$ ' + Number(v || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function formatPhone(raw) {
    const d = String(raw || '').replace(/\D/g, '');
    let local = (d.length >= 12 && d.startsWith('55')) ? d.slice(2) : d;
    if (local.length === 11) return `(${local.slice(0,2)}) ${local.slice(2,7)}-${local.slice(7)}`;
    if (local.length === 10) return `(${local.slice(0,2)}) ${local.slice(2,6)}-${local.slice(6)}`;
    return raw || '-';
}

function formatDateTime(iso) {
    if (!iso) return '';
    const d = new Date(String(iso).replace(' ', 'T'));
    if (isNaN(d.getTime())) return iso;
    return d.toLocaleString('pt-BR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
}

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text ?? '';
    return div.innerHTML;
}

function badgeForDeliveryStatus(st) {
    st = (st || '').toLowerCase();
    const map = {
        'read':        { label: 'Lida',         bg: '#dbeafe', color: '#1e40af', border: '#93c5fd', icon: 'bi-check2-all' },
        'delivered':   { label: 'Entregue',     bg: '#dcfce7', color: '#166534', border: '#86efac', icon: 'bi-check2-all' },
        'sent':        { label: 'Enviada',      bg: '#f1f5f9', color: '#334155', border: '#cbd5e1', icon: 'bi-check2' },
        'queued':      { label: 'Na fila',      bg: '#f1f5f9', color: '#475569', border: '#cbd5e1', icon: 'bi-clock' },
        'failed':      { label: 'Falhou',       bg: '#fee2e2', color: '#991b1b', border: '#fca5a5', icon: 'bi-exclamation-triangle-fill' },
        'undelivered': { label: 'Não entregue', bg: '#fee2e2', color: '#991b1b', border: '#fca5a5', icon: 'bi-x-circle-fill' },
    };
    const cfg = map[st];
    if (!cfg) return `<span class="chip" style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1;">-</span>`;
    return `<span class="chip" style="background:${cfg.bg};color:${cfg.color};border:1px solid ${cfg.border};"><i class="bi ${cfg.icon}"></i> ${cfg.label}</span>`;
}

function badgeForFlow(flow) {
    const map = {
        'clube':          { label: 'Clube',        bg: '#f3e8ff', color: '#6b21a8', border: '#d8b4fe' },
        'first_purchase': { label: '1ª Compra',    bg: '#e0f2fe', color: '#075985', border: '#7dd3fc' },
        'no_bag':         { label: 'Recorrente',   bg: '#f1f5f9', color: '#334155', border: '#cbd5e1' },
        'regular':        { label: 'Sacolinha',    bg: '#ecfdf5', color: '#065f46', border: '#6ee7b7' },
        'pendencies':     { label: 'Pendência',    bg: '#fef3c7', color: '#92400e', border: '#fcd34d' },
    };
    const cfg = map[flow];
    if (!cfg) return '';
    return `<span class="chip ms-1" style="background:${cfg.bg};color:${cfg.color};border:1px solid ${cfg.border};">${cfg.label}</span>`;
}

function badgeForDecision(r) {
    const parts = [];
    if (r.has_receipt) {
        parts.push(`<span class="chip" style="background:#dcfce7;color:#166534;border:1px solid #86efac;"><i class="bi bi-receipt"></i> Comprovante</span>`);
    }
    if (r.decision === 'equipe') {
        parts.push(`<span class="chip" style="background:#fef3c7;color:#92400e;border:1px solid #f59e0b;"><i class="bi bi-headset"></i> ${escapeHtml(r.decision_label)}</span>`);
    } else if (r.decision === 'sacolinha') {
        parts.push(`<span class="chip" style="background:#d1fae5;color:#065f46;border:1px solid #6ee7b7;"><i class="bi bi-bag-check-fill"></i> ${escapeHtml(r.decision_label)}</span>`);
    } else if (r.decision === 'envio') {
        parts.push(`<span class="chip" style="background:#dbeafe;color:#1e40af;border:1px solid #93c5fd;"><i class="bi bi-box-seam-fill"></i> ${escapeHtml(r.decision_label)}</span>`);
    } else if (r.decision === 'cancelou') {
        parts.push(`<span class="chip" style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;"><i class="bi bi-x-octagon-fill"></i> Não vou ficar</span>`);
    } else if (r.decision === 'regularizar') {
        parts.push(`<span class="chip" style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;"><i class="bi bi-cash-coin"></i> Regularizar</span>`);
    }
    return parts.join(' ');
}

function badgeForRegua(r) {
    const st = r.followup_status || '';
    if (!st) {
        return `<span class="text-secondary small">-</span>`;
    }
    if (st === 'active') {
        let extra = '';
        if (r.touch2_sent_at) extra = ' • Lembrete 2';
        else if (r.touch1_sent_at) extra = ' • Lembrete 1';
        return `<span class="chip" style="background:#e0f2fe;color:#075985;border:1px solid #7dd3fc;"><i class="bi bi-clock-history"></i> Acompanhando${extra}</span>`;
    }
    if (st === 'declined') {
        return `<span class="chip" style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;"><i class="bi bi-x-circle"></i> Não vou ficar</span>`;
    }
    if (st === 'expired') {
        return `<span class="chip" style="background:#fef3c7;color:#92400e;border:1px solid #f59e0b;"><i class="bi bi-hourglass-bottom"></i> Vencida &gt;24h</span>`;
    }
    const protectedLabels = {
        'clube_exempt': 'Protegida (Clube)',
        'receipt_sent': 'Protegida (Comprovante)',
        'human_support': 'Protegida (Atendimento)',
        'paid': 'Protegida (Pago)',
        'paused': 'Protegida',
        'completed': 'Concluída',
    };
    const pLabel = protectedLabels[st] || 'Protegida';
    const title = escapeHtml(r.followup_reason || pLabel);
    const shortReason = r.followup_reason ? `<div class="text-secondary mt-1" style="font-size:.72rem;max-width:170px;">${title}</div>` : '';
    return `<span class="chip" style="background:#dcfce7;color:#166534;border:1px solid #86efac;" title="${title}"><i class="bi bi-shield-check"></i> ${pLabel}</span>${shortReason}`;
}

function matchesFilter(r, filterKey) {
    if (filterKey === 'all') return true;
    if (filterKey === 'sem_envio') {
        return r.is_conflict || !r.msg1_id || ['failed', 'undelivered'].includes(r.msg1_status);
    }
    if (filterKey === 'equipe') return r.decision === 'equipe';
    if (filterKey === 'comprovante') return !!r.has_receipt;
    if (filterKey === 'abriu') return !!r.opened_stage2;
    if (filterKey === 'sem_resposta') return !!r.msg1_id && !r.opened_stage2 && !['failed', 'undelivered'].includes(r.msg1_status);
    return true;
}

function renderTable() {
    const tbody = document.getElementById('tbody');
    const stripAccents = (s) => String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const q = stripAccents((document.getElementById('searchInput')?.value || '').trim());

    const filtered = ALL_ROWS.filter(r => {
        if (!matchesFilter(r, ACTIVE_FILTER)) return false;
        if (!q) return true;
        const hay = stripAccents(`${r.user_name || ''} ${r.user_handle || ''} ${r.user_whatsapp || ''} ${r.last_human_msg || ''}`);
        return hay.includes(q);
    });

    if (filtered.length === 0) {
        tbody.innerHTML = `<tr><td colspan="7" class="text-center text-secondary py-4">Nenhuma cliente encontrada neste filtro.</td></tr>`;
        return;
    }

    tbody.innerHTML = filtered.map(r => {
        const isSemEnvio = !r.is_conflict && !r.msg1_id && r.items_count > 0;
        const isFailed = ['failed', 'undelivered'].includes(r.msg1_status);
        const rowClass = r.decision === 'equipe'
            ? 'row-priority-equipe'
            : ((isSemEnvio || isFailed || r.is_conflict) ? 'row-priority-sem-envio' : '');

        // Coluna 1: Cliente
        const handleHtml = r.user_handle ? `<span class="text-secondary small">${escapeHtml(r.user_handle)}</span>` : '';
        const sacHtml = r.items_count > 0
            ? `<div class="small fw-semibold text-dark mt-1">${r.items_count} peça(s) • ${formatMoney(r.live_total)}</div>`
            : '';

        // Coluna 2: WhatsApp + Janela 24h
        const windowBadge = r.has_open_window
            ? `<div class="mt-1"><span class="chip" style="background:#dcfce7;color:#166534;border:1px solid #86efac;"><i class="bi bi-unlock-fill"></i> Janela 24h aberta</span></div>`
            : '';

        // Coluna 3: Etapa 1
        let msg1Html = '';
        if (r.is_conflict) {
            msg1Html = `<span class="chip" style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;">Conflito de número</span>`;
        } else if (r.msg1_id) {
            const chanBadge = r.msg1_channel === 'meta'
                ? `<span class="chip ms-1" style="background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;">Meta</span>`
                : `<span class="chip ms-1" style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1;">Twilio</span>`;
            msg1Html = `
                <div>${badgeForDeliveryStatus(r.msg1_status)}${chanBadge}</div>
                <div class="text-secondary small mt-1">${formatDateTime(r.msg1_at)}</div>
            `;
        } else {
            msg1Html = `<span class="chip" style="background:#fef3c7;color:#92400e;border:1px solid #f59e0b;"><i class="bi bi-exclamation-circle-fill"></i> Não enviado</span>`;
        }

        // Coluna 4: Etapa 2 (PDF + Resumo)
        let msg2Html = '<span class="text-secondary small">Aguardando clique</span>';
        if (r.is_conflict) {
            msg2Html = `<div class="text-danger fw-bold small">${escapeHtml(r.msg2_preview)}</div>`;
        } else if (r.opened_stage2) {
            const st2 = r.msg2_status ? badgeForDeliveryStatus(r.msg2_status) : `<span class="chip" style="background:#dbeafe;color:#1e40af;border:1px solid #93c5fd;">Clicou "Ver resumo"</span>`;
            const time2 = r.msg2_at || r.stage1_click_at;
            msg2Html = `
                <div>${st2}</div>
                ${r.msg2_preview ? `<div class="msg-preview mt-1" title="${escapeHtml(r.msg2_preview)}">${escapeHtml(r.msg2_preview)}</div>` : ''}
                ${time2 ? `<div class="text-secondary small">${formatDateTime(time2)}</div>` : ''}
            `;
        } else if (isSemEnvio) {
            msg2Html = '<span class="text-secondary small">-</span>';
        }

        // Coluna 5: Decisão / Última Mensagem Humana
        const decisionHtml = badgeForDecision(r);
        const humanHtml = r.last_human_msg
            ? `<div class="human-bubble mt-1" title="${escapeHtml(r.last_human_msg)}"><i class="bi bi-chat-left-text me-1 text-primary"></i>${escapeHtml(r.last_human_msg)} <span class="text-secondary" style="font-size:.7rem;">(${formatDateTime(r.last_human_at)})</span></div>`
            : '';
        const col5Html = (decisionHtml || humanHtml)
            ? `<div>${decisionHtml}${humanHtml}</div>`
            : `<span class="text-secondary small">-</span>`;

        // Coluna 7: Ações
        let actionsHtml = '';
        if (r.is_conflict) {
            actionsHtml = `<button class="btn btn-sm fw-bold" style="background:#f59e0b;color:#111827;" onclick="sendMsg2FromConflict(${r.conflict_id})">Enviar Msg2</button>`;
        } else {
            const chatBtn = `<a href="/admin/chat?user_id=${r.user_id}" target="_blank" class="btn btn-sm fw-semibold" style="background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;" title="Abrir conversa no Chat WhatsApp"><i class="bi bi-chat-dots-fill me-1"></i>Chat</a>`;
            const sendBtn = (isSemEnvio || isFailed)
                ? `<button type="button" class="btn btn-sm fw-bold ms-1" style="background:#16a34a;color:#ffffff;" onclick="sendStage1ToClient(${r.user_id}, this)" title="Enviar Template Etapa 1 via Meta Cloud API"><i class="bi bi-send-fill me-1"></i>Enviar Meta</button>`
                : '';
            actionsHtml = `<div class="d-inline-flex align-items-center">${chatBtn}${sendBtn}</div>`;
        }

        return `
            <tr class="${rowClass}">
                <td>
                    <div class="fw-bold text-dark">${escapeHtml(r.user_name)}${badgeForFlow(r.flow)}</div>
                    ${handleHtml}
                    ${sacHtml}
                </td>
                <td>
                    <div class="mono fw-semibold text-dark">${escapeHtml(formatPhone(r.user_whatsapp))}</div>
                    ${windowBadge}
                </td>
                <td>${msg1Html}</td>
                <td>${msg2Html}</td>
                <td>${col5Html}</td>
                <td>${badgeForRegua(r)}</td>
                <td class="text-end">${actionsHtml}</td>
            </tr>
        `;
    }).join('');
}

async function loadStats() {
    if (!CURRENT_LIVE_ID) return;

    const btn = document.getElementById('refreshBtn');
    const spinner = btn.querySelector('.spinner-border');
    const icon = document.getElementById('refreshIcon');

    spinner.classList.remove('d-none');
    if (icon) icon.classList.add('d-none');
    btn.disabled = true;

    try {
        document.getElementById('liveIdLabel').textContent = CURRENT_LIVE_ID;

        const res = await fetch(`/admin/whatsapp-dashboard/api/stats?live_id=${CURRENT_LIVE_ID}`, {
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();

        if (!res.ok) {
            alert(data?.error || 'Erro ao carregar dados do dashboard.');
            return;
        }

        const c = data.cards || {};
        const reg = data.regua || {};
        ALL_ROWS = data.table || [];

        document.getElementById('kpiTotalClientes').textContent = c.total_sacolinhas ?? 0;
        document.getElementById('kpiTotalValor').textContent = `${c.total_pecas ?? 0} peça(s) • ${formatMoney(c.total_valor_live ?? 0)}`;

        document.getElementById('kpiEntregues').textContent = c.primeira_entregues ?? 0;
        document.getElementById('kpiEntreguesSub').textContent = `${c.templates_enviados ?? 0} enviados • ${c.primeira_lidas ?? 0} lidos`;

        const respCount = c.primeira_respondidas ?? 0;
        const baseTaxa = (c.templates_enviados || c.total_sacolinhas || 0);
        const pctOpen = baseTaxa > 0 ? Math.round((respCount / baseTaxa) * 100) : 0;
        document.getElementById('kpiRespondidas').textContent = respCount;
        document.getElementById('kpiRespondidasSub').textContent = `${pctOpen}% abriram o PDF`;

        document.getElementById('kpiAcao').textContent = c.escolheu_acao ?? 0;
        document.getElementById('kpiAcaoSub').textContent = `${c.com_comprovante ?? 0} comprovante(s)`;

        document.getElementById('kpiEquipe').textContent = c.pediu_equipe ?? 0;

        const totalFalhasSemEnvio = (c.primeira_falhas ?? 0) + (c.sem_envio ?? 0);
        document.getElementById('kpiFalhasSemEnvio').textContent = totalFalhasSemEnvio;
        document.getElementById('kpiFalhasSub').textContent = `${c.primeira_falhas ?? 0} falhas • ${c.sem_envio ?? 0} sem envio`;

        // Régua 24h
        document.getElementById('reguaActive').textContent = reg.active ?? 0;
        document.getElementById('reguaReminders').textContent = reg.reminders_sent ?? 0;
        document.getElementById('reguaProtected').textContent = reg.protected ?? 0;
        document.getElementById('reguaDeclined').textContent = reg.declined ?? 0;
        document.getElementById('reguaExpired').textContent = reg.expired ?? 0;

        // Contadores das pílulas de filtro
        document.getElementById('cntAll').textContent = ALL_ROWS.length;
        document.getElementById('cntSemEnvio').textContent = ALL_ROWS.filter(r => matchesFilter(r, 'sem_envio')).length;
        document.getElementById('cntEquipe').textContent = ALL_ROWS.filter(r => matchesFilter(r, 'equipe')).length;
        document.getElementById('cntComprovante').textContent = ALL_ROWS.filter(r => matchesFilter(r, 'comprovante')).length;
        document.getElementById('cntAbriu').textContent = ALL_ROWS.filter(r => matchesFilter(r, 'abriu')).length;
        document.getElementById('cntSemResposta').textContent = ALL_ROWS.filter(r => matchesFilter(r, 'sem_resposta')).length;

        renderTable();

        const nowStr = new Date().toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        document.getElementById('lastUpdatedLabel').textContent = `Atualizado ${nowStr}`;
    } catch (e) {
        console.error(e);
    } finally {
        spinner.classList.add('d-none');
        if (icon) icon.classList.remove('d-none');
        btn.disabled = false;
    }
}

async function sendStage1ToClient(userId, btnEl) {
    if (!userId || !CURRENT_LIVE_ID) return;
    if (!confirm('Enviar o Template Etapa 1 (Meta Direto) da Live #' + CURRENT_LIVE_ID + ' para esta cliente agora?')) {
        return;
    }

    const origHtml = btnEl ? btnEl.innerHTML : '';
    if (btnEl) {
        btnEl.disabled = true;
        btnEl.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
    }

    try {
        const res = await fetch('/admin/whatsapp-dashboard/api/send-stage1', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify({ live_id: CURRENT_LIVE_ID, user_id: userId })
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || !data.success) {
            alert(data.error || data.message || `Falha ao enviar (HTTP ${res.status})`);
            return;
        }
        await loadStats();
    } catch (e) {
        alert('Erro de rede ao enviar via Meta.');
        console.error(e);
    } finally {
        if (btnEl) {
            btnEl.disabled = false;
            btnEl.innerHTML = origHtml;
        }
    }
}

async function sendMsg2FromConflict(conflictId) {
    if (!conflictId) return;

    try {
        const res = await fetch(`/admin/whatsapp-dashboard/api/conflicts/${conflictId}/send-msg2`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify({ live_id: CURRENT_LIVE_ID })
        });

        const data = await res.json().catch(() => null);

        if (!res.ok || data?.success === false) {
            alert(data?.error || `Falha ao enviar Msg2 (HTTP ${res.status})`);
            return;
        }

        alert('Msg2 enviada com sucesso.');
        loadStats();
    } catch (e) {
        alert('Erro de rede ao enviar Msg2.');
        console.error(e);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    loadStats();
    autoRefreshInterval = setInterval(loadStats, 30000);
});
</script>
</body>
</html>
