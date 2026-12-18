<!DOCTYPE html>
<html lang="pt-br">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>Chat WhatsApp</title>
	<link rel="icon" href="{{ asset('favicon.ico') }}">
	<link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32x32.png') }}">
	<link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">

	<meta name="csrf-token" content="{{ csrf_token() }}">

	<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
	<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

	<style>
		body { background-color:#f0f0f0; font-family:'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin:0; height:100vh; }

		.chat-layout { width:100%; height:100vh; display:flex; background:#fff; position:relative; overflow:hidden; }

		/* ===== Conversas: drawer + overlay ===== */
		.hidden { display:none !important; }

		.chat-overlay{
			position: fixed;
			inset: 0;
			background: rgba(0,0,0,.40);
		}

		.chat-drawer{
			position: fixed;
			top: 0;
			left: 0;
			height: 100vh;
			width: 360px;
			background: #f8f9fa;
			box-shadow: 0 10px 30px rgba(0,0,0,.25);
			display:flex;
			flex-direction:column;
			transition: transform 0.3s ease;
		}

		@media (max-width: 768px){
			.chat-drawer{ width: 92vw; max-width: 360px; }
		}

		/* No desktop, o drawer fica fixo na esquerda como uma sidebar */
		@media (min-width: 769px){
			.chat-drawer {
				position: static !important;
				box-shadow: none !important;
				border-right: 1px solid #ddd;
				display: flex !important;
				z-index: 1 !important;
			}
			.chat-overlay {
				display: none !important;
			}
			#chatMenuBtn {
				display: none !important;
			}
			#chatMenuCloseBtn {
				display: none !important;
			}
		}

		.sidebar-header { padding:14px 16px; background:#075e54; color:#fff; font-weight:600; }
		.conversation-list { flex:1; overflow-y:auto; }

		/* ===== Barra de busca no drawer ===== */
		.conversation-search{
			padding:10px 12px;
			border-bottom:1px solid #e6e6e6;
			background:#f8f9fa;
		}
		.conversation-search .form-control{
			border-radius:999px;
			padding-left:38px;
		}
		.conversation-search .search-icon{
			position:absolute;
			left:14px;
			top:50%;
			transform:translateY(-50%);
			color:#777;
			font-size:1rem;
			pointer-events:none;
		}
		.conversation-search-wrap{
			position:relative;
		}

		.conversation-item { position:relative; display:flex; gap:12px; align-items:center; padding:12px 14px; border-bottom:1px solid #eee; cursor:pointer; }
		.conversation-item:hover { background:#eef2f5; }
		.conversation-item.active { background:#dcf8c6; }
		.conversation-avatar { width:44px; height:44px; border-radius:50%; background:#075e54; color:#fff; display:flex; align-items:center; justify-content:center; font-weight:700; flex:0 0 auto; }
		.conversation-info { flex:1; min-width:0; }
		.conversation-name { font-weight:700; margin:0; }
		.conversation-last-message { font-size:.85em; color:#666; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
		.conversation-time { font-size:.75em; color:#999; flex:0 0 auto; }
		.unread-badge { position:absolute; top:8px; right:12px; background-color:#25d366; color:white; font-size:.7rem; font-weight:bold; min-width:18px; height:18px; border-radius:50%; display:flex; align-items:center; justify-content:center; padding:0 4px; box-shadow:0 1px 3px rgba(0,0,0,0.3); }

		/* ===== Chat principal estilo WhatsApp ===== */
		.chat-main { flex:1; display:flex; flex-direction:column; min-width:0; }
		.chat-header { background:#075e54; color:#fff; padding:14px 18px; border-bottom:1px solid #ddd; display:flex; align-items:center; justify-content:space-between; gap:10px; }
		.chat-messages { flex:1; padding:18px; overflow-y:auto; background:#efeae2; display:flex; flex-direction:column; gap:8px; }
		.message-row { display:flex; width:100%; }
		.message-bubble { max-width:72%; min-width:120px; padding:8px 11px 6px 11px; border-radius:10px; box-shadow:0 1px 1.5px rgba(11,20,26,.13); font-size:0.93rem; color:#111b21; background:#ffffff; position:relative; }
		.message-bubble.has-wa-buttons { padding-bottom:0; overflow:hidden; min-width:250px; }
		.sent-message { background:#d9fdd3; color:#111b21; margin-left:auto; border-top-right-radius:3px; }
		.received-message { background:#ffffff; color:#111b21; margin-right:auto; border-top-left-radius:3px; }
		.wa-sender-bar { display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:4px; font-size:0.71rem; }
		.wa-sender-name { font-weight:700; color:#0b5b50; }
		.wa-meta-pill { display:inline-block; padding:1px 6px; border-radius:999px; font-size:0.65rem; font-weight:700; background:#e2e8f0; color:#1e293b; }
		.wa-meta-pill.template { background:#bbf7d0; color:#065f46; }
		.wa-meta-pill.test { background:#fef3c7; color:#92400e; }
		.wa-header { font-weight:700; font-size:0.96rem; line-height:1.34; color:#111b21; margin-bottom:5px; }
		.message-content { white-space:pre-wrap; word-break:break-word; line-height:1.42; color:#111b21; }
		.message-content strong { font-weight:700; color:#111b21; }
		.message-content em { font-style:italic; }
		.message-content del { text-decoration:line-through; color:#54656f; }
		.message-content .wa-code { font-family:ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size:0.86em; background:rgba(17,27,33,0.08); color:#111b21; padding:1px 5px; border-radius:4px; }
		.message-content .wa-link { color:#027eb5; text-decoration:underline; word-break:break-all; }
		.wa-footer { font-size:0.77rem; color:#54656f; margin-top:6px; line-height:1.3; }
		.wa-button-reply-tag { display:inline-flex; align-items:center; gap:4px; font-size:0.71rem; font-weight:600; color:#027eb5; margin-bottom:3px; }
		.timestamp { font-size:0.71rem; color:#54656f; text-align:right; display:flex; justify-content:flex-end; gap:4px; align-items:center; margin-top:4px; }
		.wa-tick-read { color:#0284c7; font-weight:700; letter-spacing:-1px; }
		.wa-tick-delivered { color:#667781; letter-spacing:-1px; }
		.wa-tick-sent { color:#667781; }
		.wa-tick-failed { color:#dc2626; font-weight:700; }

		.wa-buttons { margin:7px -11px 0 -11px; border-top:1px solid rgba(17,27,33,0.12); display:flex; flex-direction:column; }
		.wa-btn-item { display:flex; align-items:center; justify-content:center; gap:6px; padding:9px 12px; font-size:0.87rem; font-weight:600; color:#027eb5; background:rgba(255,255,255,0.42); text-decoration:none; border-top:1px solid rgba(17,27,33,0.09); }
		.wa-btn-item:first-child { border-top:none; }
		a.wa-btn-item:hover { background:rgba(255,255,255,0.72); color:#0369a1; }

		.wa-doc-card { display:flex; align-items:center; gap:10px; background:rgba(17,27,33,0.06); border:1px solid rgba(17,27,33,0.09); border-radius:8px; padding:8px 10px; margin-bottom:6px; text-decoration:none; color:#111b21; cursor:pointer; }
		.wa-doc-card:hover { background:rgba(17,27,33,0.10); color:#111b21; }
		.wa-doc-icon { width:34px; height:40px; border-radius:6px; background:#dc2626; color:#ffffff; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:0.68rem; flex-shrink:0; letter-spacing:0.3px; }
		.wa-doc-meta { min-width:0; flex:1; }
		.wa-doc-name { font-weight:600; font-size:0.84rem; color:#111b21; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
		.wa-doc-sub { font-size:0.72rem; color:#54656f; }

		.attachment-box { margin-bottom:6px; }
		.attachment-link { display:inline-flex; gap:8px; align-items:center; text-decoration:none; color:#027eb5; font-weight:600; font-size:0.86rem; }
		.attachment-link .bi { font-size:1.05rem; }

		.chat-input {
			padding: 12px 14px;
			border-top: 1px solid #ddd;
			background: #f0f0f0;
			display: flex;
			align-items: flex-end;
			gap: 10px;
			flex-wrap: nowrap;
		}

		.chat-input-left {
			display: flex;
			flex-direction: column;
			gap: 6px;
			flex: 1 1 auto;
			min-width: 0;
		}

		.file-pill {
			display: none;
			align-items: center;
			gap: 8px;
			background: #fff;
			border: 1px solid #ddd;
			border-radius: 999px;
			padding: 6px 10px;
			font-size: .85rem;
			width: fit-content;
			max-width: 100%;
		}

		.file-pill .name {
			max-width: 520px;
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}

		.file-pill button {
			border: none;
			background: transparent;
			color: #b00020;
			font-weight: 700;
		}

		#messageInput {
			resize: none;
			border-radius: 18px;
			overflow-y: auto;
			line-height: 1.3;
			width: 100%;
		}

		.icon-btn {
			border: none;
			background: #ffffff;
			width: 44px;
			height: 44px;
			border-radius: 50%;
			display: flex;
			align-items: center;
			justify-content: center;
			box-shadow: 0 1px 2px rgba(0,0,0,.08);
			flex: 0 0 auto;
		}

		.icon-btn:hover { background:#f5f5f5; }

		.attach-menu-wrap { position: relative; display: inline-flex; align-items: center; }
		.attach-menu {
			position: absolute;
			bottom: 54px;
			left: 0;
			min-width: 225px;
			background: #ffffff;
			border: 1px solid #d1d5db;
			border-radius: 12px;
			box-shadow: 0 10px 25px rgba(0, 0, 0, 0.16);
			padding: 6px;
			z-index: 60;
			display: none;
		}
		.attach-menu.open { display: block; }
		.attach-menu-item {
			width: 100%;
			border: none;
			background: transparent;
			color: #111827;
			display: flex;
			align-items: center;
			gap: 10px;
			padding: 9px 12px;
			border-radius: 8px;
			font-size: 0.9rem;
			font-weight: 600;
			text-align: left;
			cursor: pointer;
		}
		.attach-menu-item:hover { background: #f3f4f6; color: #111827; }
		.attach-menu-item i { font-size: 1.05rem; width: 20px; text-align: center; }
		.attach-orders-box {
			border-top: 1px solid #e5e7eb;
			margin-top: 6px;
			padding-top: 6px;
			max-height: 220px;
			overflow-y: auto;
		}
		.attach-order-btn {
			width: 100%;
			border: 1px solid #e5e7eb;
			background: #f9fafb;
			color: #111827;
			border-radius: 8px;
			padding: 7px 10px;
			margin-bottom: 5px;
			text-align: left;
			font-size: 0.8rem;
			cursor: pointer;
			display: block;
		}
		.attach-order-btn:hover { background: #eff6ff; border-color: #93c5fd; color: #1e3a8a; }

		#sendButton { background:#075e54; color:#fff; }
		#sendButton:hover { filter:brightness(0.95); }

		.notice { padding:10px 12px; background:#fff3cd; border:1px solid #ffeeba; color:#856404; border-radius:8px; margin:12px 18px 0 18px; display:none; }
		.small-muted { font-size:.8rem; color:#e6e6e6; }

		.window-timer {
			font-size: 0.75em;
			font-weight: 600;
			color: #aeffc5;
			margin-top: 4px;
		}

		.assignment-controls {
			display: flex;
			gap: 10px;
			align-items: center;
		}

		.assignment-controls select {
			font-size: 0.8rem;
			padding: 2px 24px 2px 8px;
		}

		.assigned-info {
			font-size: 0.75em;
			color: #007bff;
			font-weight: 600;
		}
	</style>
</head>

<body>
<div class="chat-layout">
	<!-- Overlay + Drawer (conversas) -->
	<div id="chatOverlay" class="chat-overlay hidden" style="z-index: 9998;"></div>

	<aside id="chatDrawer" class="chat-drawer hidden" style="z-index: 9999;">
		<div class="sidebar-header d-flex align-items-center justify-content-between">
			<div class="d-flex align-items-center gap-2">
				<a href="{{ route('dashboard') }}" class="btn btn-sm btn-outline-light py-0 px-2" style="font-size: 0.75rem;" title="Voltar ao Painel"><i class="bi bi-arrow-left"></i> Painel</a>
				<span id="chatSidebarTitle" class="me-1">Conversas</span>
			</div>
			<div class="d-flex align-items-center gap-1">
				<button id="aiGlobalBtn" type="button" onclick="openAiConfigModal()" style="display:none; font-size:0.70rem; font-weight:700; padding:2px 8px; border-radius:999px; border:1px solid rgba(255,255,255,0.45); background:#111827; color:#ffffff; cursor:pointer;" title="Configurar Assistente IA do Chat">
					🤖 IA: Off
				</button>
				<div id="filterAdminContainer" style="display:none;">
					<select id="filterAdminSelector" class="form-select font-weight-bold" style="font-size: 0.65rem; padding: 0px 18px 0px 4px; width: auto; height: 22px; line-height: 1; background-color:#ffffff; color:#111827;" onchange="renderConversations()">
						<option value="">Todas</option>
						<option value="unassigned">Não atribuídas</option>
					</select>
				</div>
			</div>
			<button id="chatMenuCloseBtn" type="button" class="icon-btn ms-auto" title="Fechar" aria-label="Fechar menu">
				<i class="bi bi-x-lg"></i>
			</button>
		</div>

		<!-- Barra de busca -->
		<div class="conversation-search">
			<div class="conversation-search-wrap">
				<i class="bi bi-search search-icon"></i>
				<input type="text" id="conversationSearch" class="form-control form-control-sm" placeholder="Buscar conversa...">
			</div>
		</div>

		<div class="conversation-list" id="conversationList"></div>
	</aside>

	<main class="chat-main">
		<div class="chat-header">
			<button id="chatMenuBtn" type="button" class="icon-btn" title="Conversas" aria-label="Abrir conversas">
				<i class="bi bi-list" style="font-size:1.35rem;"></i>
			</button>

			<h4 id="activeChatTitle" class="m-0" style="font-size:1.05rem;">Selecione uma conversa</h4>

			<div id="activeChatMeta" class="small-muted"></div>

			<div id="assignmentControls" class="assignment-controls" style="display:none;">
				<button id="aiConvToggleBtn" type="button" onclick="toggleAiForActiveConversation()" style="display:none; font-size:0.74rem; font-weight:700; padding:4px 10px; border-radius:999px; border:1px solid rgba(255,255,255,0.35); background:#1e293b; color:#ffffff; cursor:pointer; white-space:nowrap;" title="Pausar ou retomar Piloto Automático da IA nesta conversa">
					🤖 IA Ativa
				</button>
				<select id="adminSelector" class="form-select form-select-sm" onchange="assignConversation()">
					<option value="">Ninguém</option>
				</select>
			</div>
		</div>

		<div id="aiEscalationBanner" style="display:none; background:#fef3c7; color:#92400e; border-bottom:1px solid #f59e0b; padding:8px 16px; font-size:0.82rem; font-weight:600; align-items:center; justify-content:space-between; gap:10px;">
			<span id="aiEscalationText">⚠️ IA encaminhou para atendimento humano.</span>
			<button type="button" onclick="toggleAiForActiveConversation(false)" style="background:#92400e; color:#ffffff; border:none; border-radius:6px; padding:3px 10px; font-size:0.75rem; font-weight:700; cursor:pointer;">Retomar IA</button>
		</div>

		<div class="notice" id="sendErrorBox"></div>
		<div class="chat-messages" id="chatMessages"></div>

		<div id="aiSuggestBanner" style="display:none; background:#eef2ff; color:#1e1b4b; border-top:1px solid #c7d2fe; padding:7px 14px; font-size:0.80rem; align-items:center; justify-content:space-between; gap:8px;">
			<span id="aiSuggestStatus" style="font-weight:600;"></span>
			<button type="button" onclick="document.getElementById('aiSuggestBanner').style.display='none'" style="background:transparent; border:none; color:#312e81; font-weight:700; cursor:pointer;">×</button>
		</div>

		<div class="chat-input" id="chatInput" style="display:none;">
			<input type="file" id="fileInput" style="display:none;" />

			<div class="attach-menu-wrap">
				<button type="button" class="icon-btn" id="attachButton" title="Anexar">
					<i class="bi bi-paperclip"></i>
				</button>
				@if(!(auth()->user() && auth()->user()->isBrechoParceiro()))
				<div class="attach-menu" id="attachMenu">
					<button type="button" class="attach-menu-item" id="attachOptSacolinha">
						<i class="bi bi-bag-heart-fill" style="color:#db2777;"></i>
						<span>Sacolinha (PDF)</span>
					</button>
					<button type="button" class="attach-menu-item" id="attachOptPedido">
						<i class="bi bi-box-seam-fill" style="color:#2563eb;"></i>
						<span>Pedido (PDF)</span>
					</button>
					<button type="button" class="attach-menu-item" id="attachOptArquivo">
						<i class="bi bi-file-earmark-arrow-up-fill" style="color:#374151;"></i>
						<span>Arquivo</span>
					</button>
					<div class="attach-orders-box" id="attachOrdersBox" style="display:none;"></div>
				</div>
				@endif
			</div>

			<button type="button" id="aiSuggestBtn" onclick="requestAiSuggestion()" style="display:none; border:none; background:#4f46e5; color:#ffffff; height:44px; padding:0 14px; border-radius:22px; font-weight:700; font-size:0.82rem; align-items:center; justify-content:center; gap:6px; box-shadow:0 2px 4px rgba(79,70,229,0.28); cursor:pointer; white-space:nowrap;" title="Gerar sugestão verificada com IA (lê sacolinha, saldo, pedidos e cota frete)">
				<i class="bi bi-stars"></i> <span>Sugerir IA</span>
			</button>

			<div class="chat-input-left">
				<div class="file-pill" id="filePill">
					<i class="bi bi-paperclip"></i>
					<span class="name" id="fileName">arquivo</span>
					<button type="button" id="removeFileBtn" title="Remover">×</button>
				</div>

				<textarea id="messageInput" class="form-control" rows="1" placeholder="Digite uma mensagem..."></textarea>
			</div>

			<button type="button" class="icon-btn" id="sendButton" title="Enviar">
				<i class="bi bi-send-fill"></i>
			</button>
		</div>
	</main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
let activeUserId = null;
let conversations = [];
let messagePollingInterval = null;
let sendSetupDone = false;

let currentMessageLimit = 50;
let isFetchingOlder = false;
let reachedEndOfMessages = false;

let admins = [];
let timerInterval = null;
const authUser = @json(auth()->user());
const isMaster = authUser && Number(authUser.is_admin) === 1 && (authUser.role === 'admin_master' || (!authUser.brecho_id && authUser.role !== 'brecho_admin'));

/* ===== Drawer ===== */
function setupChatDrawer(){
	const btn = document.getElementById('chatMenuBtn');
	const closeBtn = document.getElementById('chatMenuCloseBtn');
	const drawer = document.getElementById('chatDrawer');
	const overlay = document.getElementById('chatOverlay');

	function openDrawer(){
		if (!drawer || !overlay) return;
		drawer.classList.remove('hidden');
		overlay.classList.remove('hidden');

		// foca na busca ao abrir
		const search = document.getElementById('conversationSearch');
		if (search) setTimeout(() => search.focus(), 0);
	}

	function closeDrawer(){
		if (!drawer || !overlay) return;
		drawer.classList.add('hidden');
		overlay.classList.add('hidden');
	}

	if (btn) btn.addEventListener('click', openDrawer);
	if (closeBtn) closeBtn.addEventListener('click', closeDrawer);
	if (overlay) overlay.addEventListener('click', closeDrawer);

	document.addEventListener('keydown', function(e){
		if (e.key === 'Escape') closeDrawer();
	});

	window.__closeChatDrawer = closeDrawer;
}

function setupConversationSearch(){
	const input = document.getElementById('conversationSearch');
	if (!input) return;

	input.addEventListener('input', function(){
		renderConversations(); // re-render filtrando
	});

	// Esc limpa a busca quando o drawer estiver aberto
	input.addEventListener('keydown', function(e){
		if (e.key === 'Escape') {
			input.value = '';
			renderConversations();
		}
	});
}

function getConversationSearchTerm(){
	const input = document.getElementById('conversationSearch');
	return (input ? String(input.value || '').trim().toLowerCase() : '');
}

async function initialize() {
	setupChatDrawer();
	setupConversationSearch();

	if (isMaster) {
		await loadAdmins();
		document.getElementById('filterAdminContainer').style.display = 'block';
		document.getElementById('aiGlobalBtn').style.display = 'inline-flex';
		document.getElementById('aiSuggestBtn').style.display = 'inline-flex';
		await loadAiConfig();
	}
	await loadConversations();
	const preselectUserId = new URLSearchParams(window.location.search).get('user_id');
	if (preselectUserId) {
		selectConversation(preselectUserId);
	}
	setupSendMessage();

	// Infinite scroll das mensagens
	document.getElementById('chatMessages').addEventListener('scroll', async function() {
		if (this.scrollTop === 0 && !isFetchingOlder && !reachedEndOfMessages && activeUserId) {
			isFetchingOlder = true;
			const oldScrollHeight = this.scrollHeight;
			currentMessageLimit += 50;
			
			await loadMessages(activeUserId, false);
			
			this.scrollTop = this.scrollHeight - oldScrollHeight;
			isFetchingOlder = false;
		}
	});
}

document.addEventListener('DOMContentLoaded', function() {
	initialize();
});

async function loadConversations() {
	try {
		const resp = await fetch('/admin/chat/api/conversations', { headers: { 'Accept': 'application/json' } });
		const data = await resp.json();
		conversations = Array.isArray(data) ? data : [];
		renderConversations();
	} catch (e) {
		console.error(e);
	}
}

async function loadAdmins() {
	try {
		const resp = await fetch('/admin/chat/api/admins');
		admins = await resp.json();
		const selector = document.getElementById('adminSelector');
		const filterSelector = document.getElementById('filterAdminSelector');
		selector.innerHTML = '<option value="">Ninguém</option>';
		admins.forEach(admin => {
			const firstName = admin.name.split(' ')[0];
			selector.innerHTML += `<option value="${admin.id}">${firstName}</option>`;
			if (filterSelector) {
				filterSelector.innerHTML += `<option value="${admin.id}">${firstName}</option>`;
			}
		});
	} catch (e) {
		console.error('Erro ao carregar admins:', e);
	}
}

async function assignConversation() {
	if (!activeUserId) return;
	const assignedAdminId = document.getElementById('adminSelector').value;
	const token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

	try {
		const resp = await fetch('/admin/chat/api/assign', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
			body: JSON.stringify({ user_id: activeUserId, assigned_admin_id: assignedAdminId || null })
		});
		const data = await resp.json();
		if (data.success) {
			await loadConversations();
		} else {
			alert(data.error || 'Erro ao atribuir.');
		}
	} catch (e) {
		alert('Erro ao atribuir conversa.');
	}
}

setInterval(() => {
	document.querySelectorAll('.window-countdown').forEach(el => {
		if (!el.dataset.expires || el.dataset.expires === 'null') {
			el.textContent = 'Fechada';
			return;
		}
		const now = new Date().getTime();
		const expiry = parseInt(el.dataset.expires, 10);
		const diff = expiry - now;
		
		if (diff <= 0) {
			el.textContent = 'Fechada';
		} else {
			const hours = Math.floor(diff / (1000 * 60 * 60));
			const minutes = Math.floor((diff % (1000 * 60 * 60)) / (1000 * 60));
			const seconds = Math.floor((diff % (1000 * 60)) / 1000);
			el.textContent = `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
		}
	});
}, 1000);

let lastConversationsJson = '';
function renderConversations() {
	const list = document.getElementById('conversationList');

	const term = getConversationSearchTerm();

	const filterSelector = document.getElementById('filterAdminSelector');
	const selectedAdminId = filterSelector ? filterSelector.value : '';

	let filtered = conversations;
	
	// Filtra por atendente primeiro
	if (selectedAdminId === 'unassigned') {
		filtered = filtered.filter(conv => !conv.assigned_admin_id);
	} else if (selectedAdminId) {
		filtered = filtered.filter(conv => String(conv.assigned_admin_id) === String(selectedAdminId));
	}

	// Depois filtra por texto (ignorando acentos, ex: "lili" encontra "Lílian")
	const stripAccents = (s) => String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
	const normTerm = stripAccents(term);
	filtered = normTerm
		? filtered.filter(conv => {
			const name = stripAccents(conv.user_name || ('Usuário #' + conv.user_id));
			const whatsapp = stripAccents(conv.user_whatsapp || '');
			const lastText = stripAccents(conv.last_message_body || '');
			const assigned = stripAccents(conv.assigned_admin_name || '');
			return name.includes(normTerm) || whatsapp.includes(normTerm) || lastText.includes(normTerm) || assigned.includes(normTerm);
		})
		: filtered;
	const currentJson = JSON.stringify({ filtered, activeUserId });
	if (currentJson === lastConversationsJson) return;
	lastConversationsJson = currentJson;

	// Remove items that are no longer in the filtered list
	const currentElements = Array.from(list.children);
	currentElements.forEach(el => {
		const userId = el.dataset.userId;
		if (!filtered.find(c => String(c.user_id) === String(userId))) {
			el.remove();
		}
	});

	// Reorder and update/create items
	let previousNode = null;
	filtered.forEach(conv => {
		let item = document.querySelector(`.conversation-item[data-user-id="${conv.user_id}"]`);
		
		if (!item) {
			// Create new item
			item = document.createElement('div');
			item.className = 'conversation-item';
			item.dataset.userId = conv.user_id;
			item.onclick = () => selectConversation(conv.user_id);

			const avatar = document.createElement('div');
			avatar.className = 'conversation-avatar';
			item.appendChild(avatar);

			const info = document.createElement('div');
			info.className = 'conversation-info';
			item.appendChild(info);

			const time = document.createElement('div');
			time.className = 'conversation-time window-countdown';
			item.appendChild(time);
		}

		// Update properties
		item.className = 'conversation-item' + (String(conv.user_id) === String(activeUserId) ? ' active' : '');
		
		const avatar = item.querySelector('.conversation-avatar');
		const firstName = (conv.user_name || 'U').charAt(0).toUpperCase();
		if (avatar.textContent !== firstName) avatar.textContent = firstName;

		const info = item.querySelector('.conversation-info');
		const channelBadge = conv.last_channel === 'meta_cloud'
			? ` <span style="display:inline-block;padding:1px 6px;border-radius:999px;font-size:10px;font-weight:700;background:#d1fae5;color:#065f46;vertical-align:middle;margin-left:4px;">Meta Direto</span>`
			: '';
		const aiBadge = (isMaster && conv.ai_paused && conv.ai_escalation_reason)
			? ` <span style="display:inline-block;padding:1px 6px;border-radius:999px;font-size:10px;font-weight:700;background:#fef3c7;color:#92400e;vertical-align:middle;margin-left:4px;" title="${escapeHtml(conv.ai_escalation_reason)}">⚠️ Humano</span>`
			: '';
		const removalBadge = (isMaster && conv.pending_physical_removal)
			? (conv.pending_physical_removal.status === 'declined'
				? ` <span style="display:inline-block;padding:1px 6px;border-radius:999px;font-size:10px;font-weight:700;background:#fee2e2;color:#991b1b;vertical-align:middle;margin-left:4px;" title="Cliente desistiu — retirar itens fisicamente da sacolinha">📦 Retirar #${escapeHtml(conv.pending_physical_removal.live_id)}</span>`
				: ` <span style="display:inline-block;padding:1px 6px;border-radius:999px;font-size:10px;font-weight:700;background:#ffedd5;color:#9a3412;vertical-align:middle;margin-left:4px;" title="Prazo 24h vencido — conferir e retirar itens fisicamente">⏰ Venceu #${escapeHtml(conv.pending_physical_removal.live_id)}</span>`)
			: '';
		let infoHTML = `<h6 class="conversation-name">${escapeHtml(conv.user_name || 'Usuário #' + conv.user_id)}${channelBadge}${aiBadge}${removalBadge}</h6>`;
		if (conv.last_message_has_media === 1) {
			const isPdfLast = String(conv.last_media_content_type || '').toLowerCase() === 'application/pdf';
			const mediaIcon = isPdfLast ? 'bi-file-earmark-pdf-fill text-danger' : 'bi-image';
			const mediaLabel = isPdfLast ? 'PDF' : 'Mídia';
			const previewTxt = conv.last_message_body && !/^\[(image|imagem|media|audio|video|document)\]$/i.test(conv.last_message_body)
				? ' ' + escapeHtml(conv.last_message_body)
				: ' ' + mediaLabel;
			infoHTML += `<div class="conversation-last-message"><i class="bi ${mediaIcon}"></i>${previewTxt}</div>`;
		} else {
			infoHTML += `<div class="conversation-last-message">${escapeHtml(conv.last_message_body || '')}</div>`;
		}
		if (conv.assigned_admin_name) {
			infoHTML += `<div class="assigned-info">Atribuído a: ${escapeHtml(conv.assigned_admin_name)}</div>`;
		}
		if (info.innerHTML !== infoHTML) info.innerHTML = infoHTML;

		const time = item.querySelector('.conversation-time');
		if (conv.window_expires_timestamp) {
			time.dataset.expires = conv.window_expires_timestamp;
			// Update text manually if needed or let the interval handle it
		} else {
			time.removeAttribute('data-expires');
			time.textContent = 'Fechada';
		}

		// Update badge
		let badge = item.querySelector('.unread-badge');
		if (conv.unread_count && Number(conv.unread_count) > 0) {
			if (!badge) {
				badge = document.createElement('div');
				badge.className = 'unread-badge';
				item.appendChild(badge);
			}
			badge.textContent = String(conv.unread_count);
		} else if (badge) {
			badge.remove();
		}

		// Enforce correct order
		if (!previousNode) {
			if (list.firstChild !== item) list.insertBefore(item, list.firstChild);
		} else {
			if (previousNode.nextSibling !== item) list.insertBefore(item, previousNode.nextSibling);
		}
		previousNode = item;
	});
}

async function selectConversation(userId) {
	activeUserId = userId;
	currentMessageLimit = 50;
	isFetchingOlder = false;
	reachedEndOfMessages = false;

	const conv = conversations.find(c => String(c.user_id) === String(userId));
	document.getElementById('activeChatTitle').textContent = conv?.user_name ? conv.user_name : ('Usuário #' + userId);

	if (isMaster) {
		document.getElementById('assignmentControls').style.display = 'flex';
		document.getElementById('adminSelector').value = conv?.assigned_admin_id || '';
		updateActiveConvAiUI(conv);
	}
	const suggestBanner = document.getElementById('aiSuggestBanner');
	if (suggestBanner) suggestBanner.style.display = 'none';



	document.getElementById('activeChatMeta').textContent = conv?.user_whatsapp ? conv.user_whatsapp : '';
	document.getElementById('chatInput').style.display = 'flex';

	// Remove active de todos e adiciona no selecionado sem re-renderizar a lista inteira
	document.querySelectorAll('.conversation-item').forEach(el => el.classList.remove('active'));
	const clickedEl = document.querySelector(`.conversation-item[data-user-id="${userId}"]`);
	if (clickedEl) clickedEl.classList.add('active');

	await loadMessages(userId, true);
	await markMessagesAsRead(userId);
	startPolling(userId);

	if (window.__closeChatDrawer) window.__closeChatDrawer();
}

function startPolling(userId) {
	if (messagePollingInterval) clearInterval(messagePollingInterval);

	messagePollingInterval = setInterval(async () => {
		if (!activeUserId) return;
		await loadConversations();
		await loadMessages(activeUserId, false);
	}, 2500);
}

async function loadMessages(userId, scrollToBottom = true) {
	try {
		const resp = await fetch(`/admin/chat/api/messages/${userId}?limit=${currentMessageLimit}`, { headers: { 'Accept': 'application/json' } });
		const messages = await resp.json();
		
		if (Array.isArray(messages) && messages.length < currentMessageLimit) {
			reachedEndOfMessages = true;
		}
		
		renderMessages(Array.isArray(messages) ? messages : [], scrollToBottom);
	} catch (e) {
		console.error(e);
	}
}

let lastMessagesJson = '';
function renderMessages(messages, scrollToBottom = true) {
	const currentJson = JSON.stringify({ messages, activeUserId });
	if (currentJson === lastMessagesJson) return;
	lastMessagesJson = currentJson;

	const box = document.getElementById('chatMessages');
	const wasAtBottom = box.scrollHeight - box.scrollTop <= box.clientHeight + 20;

	box.innerHTML = '';

	messages.forEach(msg => {
		const row = document.createElement('div');
		row.className = 'message-row';

		const ui = (msg.wa_ui && typeof msg.wa_ui === 'object') ? msg.wa_ui : null;
		const buttons = (ui && Array.isArray(ui.buttons)) ? ui.buttons.filter(b => b && b.title) : [];

		const bubble = document.createElement('div');
		const isOutbound = String(msg.direction) === 'outbound';
		bubble.className = 'message-bubble ' + (isOutbound ? 'sent-message' : 'received-message') + (buttons.length > 0 ? ' has-wa-buttons' : '');

		if (isOutbound) {
			const senderBar = document.createElement('div');
			senderBar.className = 'wa-sender-bar';

			const pillsWrap = document.createElement('div');
			pillsWrap.style.display = 'flex';
			pillsWrap.style.gap = '4px';
			pillsWrap.style.flexWrap = 'wrap';

			if (ui && ui.is_test) {
				const testPill = document.createElement('span');
				testPill.className = 'wa-meta-pill test';
				testPill.textContent = ui.test_label || 'TESTE';
				pillsWrap.appendChild(testPill);
			}
			if (ui && ui.kind === 'template') {
				const tplPill = document.createElement('span');
				tplPill.className = 'wa-meta-pill template';
				tplPill.textContent = 'Template';
				pillsWrap.appendChild(tplPill);
			}

			const adminLabel = document.createElement('span');
			adminLabel.className = 'wa-sender-name ms-auto d-inline-flex align-items-center gap-1';
			if (msg.message_type === 'ai_chat' || msg.admin_name === 'Mani da Mania') {
				const av = document.createElement('img');
				av.src = '/images/mani-avatar.jpg';
				av.alt = 'Mani da Mania';
				av.style.width = '18px';
				av.style.height = '18px';
				av.style.borderRadius = '50%';
				av.style.objectFit = 'cover';
				av.style.border = '1px solid #f472b6';
				adminLabel.appendChild(av);
			}
			const lblSpan = document.createElement('span');
			lblSpan.textContent = msg.admin_name ? msg.admin_name : 'Sistema';
			adminLabel.appendChild(lblSpan);

			senderBar.appendChild(pillsWrap);
			senderBar.appendChild(adminLabel);
			bubble.appendChild(senderBar);
		} else if (ui && ui.kind === 'button_reply') {
			const replyTag = document.createElement('div');
			replyTag.className = 'wa-button-reply-tag';
			replyTag.innerHTML = `<i class="bi bi-reply-fill"></i><span>Tocou no botão</span>`;
			bubble.appendChild(replyTag);
		}

		// Mídia no topo do balão (PDF ou Imagem), igual ao WhatsApp
		const isImage = msg.has_media && msg.download_url && (
			(msg.media_content_type && msg.media_content_type.startsWith('image/')) ||
			(msg.media_url && /\.(jpg|jpeg|png|gif|webp)($|\?)/i.test(msg.media_url))
		);
		const isPdf = msg.has_media && msg.download_url && (
			(msg.media_content_type && msg.media_content_type === 'application/pdf') ||
			(msg.media_url && /\.pdf($|\?)/i.test(msg.media_url))
		);

		if (msg.has_media && msg.download_url) {
			if (isImage) {
				const attach = document.createElement('div');
				attach.className = 'attachment-box';

				const link = document.createElement('a');
				link.href = '#';
				link.onclick = (e) => {
					e.preventDefault();
					openMediaViewer(msg.download_url, msg.media_content_type, 'anexo-' + msg.id);
				};

				const img = document.createElement('img');
				img.src = msg.download_url;
				img.alt = 'Anexo';
				img.style.maxHeight = '220px';
				img.style.maxWidth = '260px';
				img.style.borderRadius = '8px';
				img.style.cursor = 'pointer';
				img.style.objectFit = 'cover';
				img.style.display = 'block';

				img.onload = () => {
					if (scrollToBottom || box.scrollHeight - box.scrollTop <= box.clientHeight + 100) {
						box.scrollTop = box.scrollHeight;
					}
				};

				link.appendChild(img);
				attach.appendChild(link);
				bubble.appendChild(attach);
			} else if (isPdf) {
				const docCard = document.createElement('a');
				docCard.className = 'wa-doc-card';
				docCard.href = '#';
				const docName = (ui && ui.filename) ? ui.filename : ('documento-' + msg.id + '.pdf');
				docCard.onclick = (e) => {
					e.preventDefault();
					openMediaViewer(msg.download_url, 'application/pdf', docName);
				};
				docCard.innerHTML = `
					<div class="wa-doc-icon">PDF</div>
					<div class="wa-doc-meta">
						<div class="wa-doc-name">${escapeHtml(docName)}</div>
						<div class="wa-doc-sub">Documento PDF • Clique para abrir</div>
					</div>
					<i class="bi bi-download" style="color:#54656f; font-size:1.05rem;"></i>
				`;
				bubble.appendChild(docCard);
			} else {
				const attach = document.createElement('div');
				attach.className = 'attachment-box';

				const link = document.createElement('a');
				link.className = 'attachment-link';
				link.href = '#';
				link.onclick = (e) => {
					e.preventDefault();
					openMediaViewer(msg.download_url, msg.media_content_type, 'anexo-' + msg.id);
				};

				const icon = document.createElement('i');
				icon.className = 'bi bi-paperclip';

				const label = document.createElement('span');
				label.textContent = 'Baixar anexo';

				link.appendChild(icon);
				link.appendChild(label);
				attach.appendChild(link);
				bubble.appendChild(attach);
			}
		}

		// Cabeçalho em negrito (mensagens interativas WhatsApp)
		if (ui && ui.header) {
			const headerEl = document.createElement('div');
			headerEl.className = 'wa-header';
			headerEl.innerHTML = formatWhatsAppText(ui.header);
			bubble.appendChild(headerEl);
		}

		// Corpo formatado no padrão nativo do WhatsApp (*negrito*, _itálico_, ~tachado~, `código`, links)
		let rawBody = String(msg.body || '');
		const isMediaPlaceholder = msg.has_media && /^\[(image|imagem|foto|photo|video|audio|document|mídia|media)\]$/i.test(rawBody.trim());
		if (rawBody.trim() === '[reaction]') {
			rawBody = '👍 Reagiu à mensagem';
		}

		if (rawBody.trim() !== '' && !isMediaPlaceholder) {
			const content = document.createElement('div');
			content.className = 'message-content';
			content.innerHTML = formatWhatsAppText(rawBody);
			bubble.appendChild(content);
		}

		// Rodapé suave (mensagens interativas / templates)
		if (ui && ui.footer) {
			const footerEl = document.createElement('div');
			footerEl.className = 'wa-footer';
			footerEl.innerHTML = formatWhatsAppText(ui.footer);
			bubble.appendChild(footerEl);
		}

		const ts = document.createElement('div');
		ts.className = 'timestamp';
		ts.innerHTML = `<span>${msg.created_at ? formatTime(msg.created_at) : ''}</span>${isOutbound ? renderTicks(msg) : ''}`;
		bubble.appendChild(ts);

		// Botões nativos na base do balão (Quick Reply / CTA URL), igual ao WhatsApp
		if (buttons.length > 0) {
			const btnWrap = document.createElement('div');
			btnWrap.className = 'wa-buttons';
			buttons.forEach(btn => {
				if (btn.type === 'url' && btn.url) {
					const a = document.createElement('a');
					a.className = 'wa-btn-item';
					a.href = btn.url;
					a.target = '_blank';
					a.rel = 'noopener noreferrer';
					a.innerHTML = `<i class="bi bi-box-arrow-up-right"></i><span>${escapeHtml(btn.title)}</span>`;
					btnWrap.appendChild(a);
				} else {
					const div = document.createElement('div');
					div.className = 'wa-btn-item';
					div.innerHTML = `<i class="bi bi-reply-fill"></i><span>${escapeHtml(btn.title)}</span>`;
					btnWrap.appendChild(div);
				}
			});
			bubble.appendChild(btnWrap);
		}

		row.appendChild(bubble);
		box.appendChild(row);
	});

	if (scrollToBottom || wasAtBottom) {
		box.scrollTop = box.scrollHeight;
		setTimeout(() => {
			box.scrollTop = box.scrollHeight;
		}, 100);
	}
}

function renderTicks(message) {
	const status = String(message.status || '').toLowerCase();
	if (!status) return '';
	if (status === 'read') return `<span class="wa-tick-read" title="Lida">✓✓</span>`;
	if (status === 'delivered') return `<span class="wa-tick-delivered" title="Entregue">✓✓</span>`;
	if (status === 'sent' || status === 'queued') return `<span class="wa-tick-sent" title="Enviada">✓</span>`;
	if (status === 'failed' || status === 'undelivered') return `<span class="wa-tick-failed" title="Falhou">!</span>`;
	return `<span class="wa-tick-sent" title="${escapeHtml(status)}">✓</span>`;
}

function setupSendMessage() {
	if (sendSetupDone) return;
	sendSetupDone = true;

	const input = document.getElementById('messageInput');
	const sendBtn = document.getElementById('sendButton');
	const attachBtn = document.getElementById('attachButton');
	const fileInput = document.getElementById('fileInput');
	const filePill = document.getElementById('filePill');
	const fileName = document.getElementById('fileName');
	const removeFileBtn = document.getElementById('removeFileBtn');

	const maxLines = 4;
	function autoResizeTextarea() {
		input.style.height = 'auto';
		const computed = window.getComputedStyle(input);
		const lineHeight = parseFloat(computed.lineHeight) || 18;
		const paddingTop = parseFloat(computed.paddingTop) || 0;
		const paddingBottom = parseFloat(computed.paddingBottom) || 0;
		const maxHeight = (lineHeight * maxLines) + paddingTop + paddingBottom;

		const newHeight = Math.min(input.scrollHeight, maxHeight);
		input.style.height = newHeight + 'px';
		input.style.overflowY = (input.scrollHeight > maxHeight) ? 'auto' : 'hidden';
	}

	input.addEventListener('input', autoResizeTextarea);
	input.addEventListener('paste', () => setTimeout(autoResizeTextarea, 0));

	const attachMenu = document.getElementById('attachMenu');
	const attachOptSacolinha = document.getElementById('attachOptSacolinha');
	const attachOptPedido = document.getElementById('attachOptPedido');
	const attachOptArquivo = document.getElementById('attachOptArquivo');
	const attachOrdersBox = document.getElementById('attachOrdersBox');
	let pendingSystemAttachment = null;

	function closeAttachMenu() {
		if (attachMenu) attachMenu.classList.remove('open');
		if (attachOrdersBox) {
			attachOrdersBox.style.display = 'none';
			attachOrdersBox.innerHTML = '';
		}
	}

	async function prepareSystemPdf(type, pedidoId = null) {
		hideSendError();
		if (!activeUserId) return;
		closeAttachMenu();

		attachBtn.disabled = true;
		try {
			const qs = new URLSearchParams({ type });
			if (pedidoId) qs.append('pedido_id', String(pedidoId));
			const resp = await fetch(`/admin/chat/api/prepare-pdf/${activeUserId}?${qs.toString()}`, {
				headers: { 'Accept': 'application/json' }
			});
			const data = await resp.json().catch(() => ({}));
			if (!resp.ok || !data.success) {
				showSendError(data?.error || 'Não foi possível preparar o PDF.');
				return;
			}

			fileInput.value = '';
			pendingSystemAttachment = {
				userId: activeUserId,
				type: data.attachment_type,
				pedidoId: data.pedido_id || null,
				filename: data.filename || 'documento.pdf',
			};
			fileName.textContent = pendingSystemAttachment.filename;
			filePill.style.display = 'inline-flex';
			if (!input.value.trim() && data.default_body) {
				input.value = data.default_body;
			}
			autoResizeTextarea();
			input.focus();
		} catch (e) {
			console.error(e);
			showSendError('Falha de rede ao preparar PDF.');
		} finally {
			attachBtn.disabled = false;
		}
	}

	if (attachMenu) {
		attachBtn.addEventListener('click', (e) => {
			e.stopPropagation();
			if (attachMenu.classList.contains('open')) {
				closeAttachMenu();
			} else {
				if (attachOrdersBox) {
					attachOrdersBox.style.display = 'none';
					attachOrdersBox.innerHTML = '';
				}
				attachMenu.classList.add('open');
			}
		});

		document.addEventListener('click', (e) => {
			if (!attachMenu.contains(e.target) && e.target !== attachBtn) {
				closeAttachMenu();
			}
		});

		attachOptArquivo.addEventListener('click', () => {
			closeAttachMenu();
			fileInput.click();
		});

		attachOptSacolinha.addEventListener('click', () => prepareSystemPdf('sacolinha'));

		attachOptPedido.addEventListener('click', async () => {
			if (!activeUserId) return;
			attachOrdersBox.style.display = 'block';
			attachOrdersBox.innerHTML = '<div style="font-size:0.78rem; color:#4b5563; padding:6px;">Carregando pedidos...</div>';

			try {
				const resp = await fetch(`/admin/chat/api/client-orders/${activeUserId}`, {
					headers: { 'Accept': 'application/json' }
				});
				const data = await resp.json().catch(() => ({}));
				const orders = data.orders || [];

				if (!resp.ok || !data.success) {
					closeAttachMenu();
					showSendError(data?.error || 'Erro ao buscar pedidos.');
					return;
				}
				if (orders.length === 0) {
					closeAttachMenu();
					showSendError('Esta cliente ainda não possui pedidos.');
					return;
				}
				if (orders.length === 1) {
					await prepareSystemPdf('pedido', orders[0].id);
					return;
				}

				attachOrdersBox.innerHTML = '<div style="font-size:0.72rem; font-weight:700; color:#4b5563; padding:2px 4px 6px; text-transform:uppercase;">Escolha o pedido:</div>';
				orders.forEach((p) => {
					const btn = document.createElement('button');
					btn.type = 'button';
					btn.className = 'attach-order-btn';
					btn.innerHTML = `<div style="font-weight:700;">${escapeHtml(p.numero_pedido)} • R$ ${escapeHtml(p.valor_total)}</div>`
						+ `<div style="font-size:0.72rem; color:#4b5563;">${escapeHtml(p.data)} • ${escapeHtml(p.status_pedido || 'Em andamento')}</div>`;
					btn.addEventListener('click', () => prepareSystemPdf('pedido', p.id));
					attachOrdersBox.appendChild(btn);
				});
			} catch (e) {
				console.error(e);
				closeAttachMenu();
				showSendError('Falha ao carregar pedidos da cliente.');
			}
		});
	} else {
		attachBtn.addEventListener('click', () => fileInput.click());
	}

	fileInput.addEventListener('change', () => {
		const file = fileInput.files && fileInput.files[0] ? fileInput.files[0] : null;
		if (!file) {
			if (!pendingSystemAttachment) filePill.style.display = 'none';
			return;
		}
		pendingSystemAttachment = null;
		fileName.textContent = file.name;
		filePill.style.display = 'inline-flex';
		autoResizeTextarea();
	});

	removeFileBtn.addEventListener('click', () => {
		fileInput.value = '';
		pendingSystemAttachment = null;
		filePill.style.display = 'none';
	});

	input.addEventListener('keydown', async (e) => {
		if (e.key === 'Enter' && !e.shiftKey) {
			e.preventDefault();
			await doSend();
		}
	});

	sendBtn.addEventListener('click', async () => doSend());

	async function doSend() {
		hideSendError();
		if (!activeUserId) return;

		const body = input.value.trim();
		const file = fileInput.files && fileInput.files[0] ? fileInput.files[0] : null;
		const sysAtt = (pendingSystemAttachment && pendingSystemAttachment.userId === activeUserId)
			? pendingSystemAttachment
			: null;

		if (!body && !file && !sysAtt) return;

		const token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
		const form = new FormData();
		form.append('user_id', String(activeUserId));
		form.append('body', body);
		if (file) {
			form.append('file', file);
		} else if (sysAtt) {
			form.append('attachment_type', sysAtt.type);
			if (sysAtt.pedidoId) form.append('pedido_id', String(sysAtt.pedidoId));
		}

		sendBtn.disabled = true;
		attachBtn.disabled = true;

		try {
			const resp = await fetch('/admin/chat/api/send', {
				method: 'POST',
				headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' },
				body: form
			});

			const data = await resp.json().catch(() => ({}));

			if (!resp.ok || !data.success) {
				showSendError(data?.error || 'Erro ao enviar.');
				return;
			}

			input.value = '';
			fileInput.value = '';
			pendingSystemAttachment = null;
			filePill.style.display = 'none';
			autoResizeTextarea();

			await loadMessages(activeUserId, true);
			await loadConversations();
		} catch (e) {
			console.error(e);
			showSendError('Falha de rede ao enviar.');
		} finally {
			sendBtn.disabled = false;
			attachBtn.disabled = false;
		}
	}
}

function showSendError(msg) {
	const box = document.getElementById('sendErrorBox');
	box.style.display = 'block';
	box.textContent = msg;
}

function hideSendError() {
	const box = document.getElementById('sendErrorBox');
	box.style.display = 'none';
	box.textContent = '';
}

function formatTime(isoString) {
	try {
		const d = new Date(isoString);
		return d.toLocaleString('pt-BR', { day:'2-digit', month:'2-digit', hour:'2-digit', minute:'2-digit' });
	} catch {
		return '';
	}
}

function escapeHtml(text) {
	return String(text)
		.replaceAll('&', '&amp;')
		.replaceAll('<', '&lt;')
		.replaceAll('>', '&gt;')
		.replaceAll('"', '&quot;')
		.replaceAll("'", '&#039;');
}

/**
 * Formata texto seguindo a sintaxe nativa do WhatsApp:
 * *negrito*, _itálico_, ~tachado~, `código`, ```bloco``` e URLs clicáveis.
 */
function formatWhatsAppText(rawText) {
	let text = escapeHtml(rawText || '');
	const tokens = [];
	const pushToken = (html) => {
		const idx = tokens.length;
		tokens.push(html);
		return `\u0000WATOKEN${idx}\u0000`;
	};

	// 1) Protege blocos de código ```...``` e código inline `...`
	text = text.replace(/```([\s\S]+?)```/g, (_, code) =>
		pushToken(`<code class="wa-code">${code}</code>`)
	);
	text = text.replace(/`([^`\n]+)`/g, (_, code) =>
		pushToken(`<code class="wa-code">${code}</code>`)
	);

	// 2) Protege URLs (evita que "_" dentro da URL vire itálico)
	text = text.replace(/(https?:\/\/[^\s<]+)/gi, (url) => {
		const clean = url.replace(/[.,!?;:)]+$/, '');
		const trail = url.slice(clean.length);
		return pushToken(`<a href="${clean}" target="_blank" rel="noopener noreferrer" class="wa-link">${clean}</a>`) + trail;
	});

	// 3) Negrito (*texto* — padrão WhatsApp, ignora "* " de lista)
	text = text.replace(/(^|[^A-Za-z0-9À-ÿ*])\*([^\s*](?:[^*\n]*[^\s*])?)\*(?=[^A-Za-z0-9À-ÿ*]|$)/g, '$1<strong>$2</strong>');

	// 4) Itálico (_texto_)
	text = text.replace(/(^|[^A-Za-z0-9À-ÿ_])_([^\s_](?:[^_\n]*[^\s_])?)_(?=[^A-Za-z0-9À-ÿ_]|$)/g, '$1<em>$2</em>');

	// 5) Tachado (~texto~)
	text = text.replace(/(^|[^A-Za-z0-9À-ÿ~])~([^\s~](?:[^~\n]*[^\s~])?)~(?=[^A-Za-z0-9À-ÿ~]|$)/g, '$1<del>$2</del>');

	// 6) Restaura tokens protegidos (códigos e links)
	text = text.replace(/\u0000WATOKEN(\d+)\u0000/g, (_, i) => tokens[Number(i)] ?? '');

	return text;
}

async function markMessagesAsRead(userId) {
	try {
		const token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
		await fetch(`/admin/chat/api/mark-read/${userId}`, {
			method: 'POST',
			headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' }
		});
	} catch (e) {}
}

window.addEventListener('beforeunload', () => {
	if (messagePollingInterval) clearInterval(messagePollingInterval);
	if (timerInterval) clearInterval(timerInterval);
});

/* ===== MEDIA VIEWER LIGHTBOX ===== */
function openMediaViewer(url, mimeType, filename) {
	const modal = document.getElementById('mediaViewerModal');
	const content = document.getElementById('mediaViewerContent');
	const downloadBtn = document.getElementById('downloadMediaBtn');
	if (!modal || !content) return;

	content.innerHTML = ''; // Limpa anterior
	
	const type = String(mimeType || '').toLowerCase();
	
	if (downloadBtn) {
		downloadBtn.href = url;
		downloadBtn.setAttribute('download', filename || 'anexo');
	}
	
	if (type.startsWith('image/') || /\.(jpg|jpeg|png|gif|webp)($|\?)/i.test(url)) {
		const img = document.createElement('img');
		img.src = url;
		img.className = 'img-fluid';
		img.style.maxHeight = '85vh';
		img.style.maxWidth = '90%';
		img.style.objectFit = 'contain';
		content.appendChild(img);
	} else if (type === 'application/pdf' || /\.pdf($|\?)/i.test(url)) {
		const iframe = document.createElement('iframe');
		iframe.src = url;
		iframe.style.width = '90%';
		iframe.style.height = '85vh';
		iframe.style.border = 'none';
		iframe.style.borderRadius = '8px';
		iframe.style.background = '#fff';
		content.appendChild(iframe);
	} else if (type.startsWith('video/') || /\.(mp4|webm|ogg)($|\?)/i.test(url)) {
		const video = document.createElement('video');
		video.src = url;
		video.controls = true;
		video.style.maxHeight = '85vh';
		video.style.maxWidth = '90%';
		content.appendChild(video);
	} else if (type.startsWith('audio/') || /\.(mp3|wav|ogg)($|\?)/i.test(url)) {
		const audio = document.createElement('audio');
		audio.src = url;
		audio.controls = true;
		content.appendChild(audio);
	} else {
		window.open(url, '_blank');
		return;
	}

	modal.classList.remove('hidden');
	modal.style.display = 'flex';
}

function closeMediaViewer() {
	const modal = document.getElementById('mediaViewerModal');
	const content = document.getElementById('mediaViewerContent');
	if (modal) {
		modal.classList.add('hidden');
		modal.style.display = 'none';
	}
	if (content) content.innerHTML = '';
}

document.addEventListener('DOMContentLoaded', function() {
	const closeBtn = document.getElementById('closeMediaViewer');
	const modal = document.getElementById('mediaViewerModal');
	if (closeBtn) closeBtn.addEventListener('click', closeMediaViewer);
	if (modal) {
		modal.addEventListener('click', function(e) {
			if (e.target === this) {
				closeMediaViewer();
			}
		});
	}
	document.addEventListener('keydown', function(e){
		if (e.key === 'Escape') {
			closeMediaViewer();
			closeAiConfigModal();
		}
	});
});

/* ===== Assistente IA do Chat (Exclusivo Matriz) ===== */
let aiConfigState = { mode: 'off', test_phone: '5548984136870', model: 'gemini-2.5-pro', human_cooldown_minutes: 30 };

async function loadAiConfig() {
	try {
		const resp = await fetch('/admin/chat/api/ai-config', { headers: { 'Accept': 'application/json' } });
		const data = await resp.json();
		if (data.success && data.config) {
			aiConfigState = data.config;
			renderAiGlobalButton();
		}
	} catch (e) { console.error(e); }
}

function renderAiGlobalButton() {
	const btn = document.getElementById('aiGlobalBtn');
	if (!btn) return;
	const maniImg = '<img src="/images/mani-avatar.jpg" alt="Mani da Mania" style="width:16px;height:16px;border-radius:50%;object-fit:cover;vertical-align:middle;margin-right:4px;border:1px solid rgba(255,255,255,0.6);">';
	if (aiConfigState.mode === 'auto') {
		btn.innerHTML = maniImg + 'Mani: Auto';
		btn.style.background = '#15803d';
		btn.style.color = '#ffffff';
	} else if (aiConfigState.mode === 'test') {
		btn.innerHTML = maniImg + 'Mani: Teste';
		btn.style.background = '#b45309';
		btn.style.color = '#ffffff';
	} else {
		btn.innerHTML = maniImg + 'Mani: Off';
		btn.style.background = '#1f2937';
		btn.style.color = '#ffffff';
	}
}

function openAiConfigModal() {
	const modal = document.getElementById('aiConfigModal');
	if (!modal) return;
	document.getElementById('aiModeSelect').value = aiConfigState.mode || 'off';
	document.getElementById('aiTestPhoneInput').value = aiConfigState.test_phone || '5548984136870';
	document.getElementById('aiModelSelect').value = aiConfigState.model || 'gemini-2.5-flash';
	document.getElementById('aiCooldownInput').value = aiConfigState.human_cooldown_minutes || 30;
	modal.style.display = 'flex';
}

function closeAiConfigModal() {
	const modal = document.getElementById('aiConfigModal');
	if (modal) modal.style.display = 'none';
}

async function saveAiConfig() {
	const payload = {
		mode: document.getElementById('aiModeSelect').value,
		test_phone: document.getElementById('aiTestPhoneInput').value,
		model: document.getElementById('aiModelSelect').value,
		human_cooldown_minutes: parseInt(document.getElementById('aiCooldownInput').value, 10) || 30,
	};
	try {
		const resp = await fetch('/admin/chat/api/ai-config', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'Accept': 'application/json',
				'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
			},
			body: JSON.stringify(payload)
		});
		const data = await resp.json();
		if (data.success && data.config) {
			aiConfigState = data.config;
			renderAiGlobalButton();
			closeAiConfigModal();
		} else {
			alert(data.error || 'Erro ao salvar configuração da IA.');
		}
	} catch (e) {
		alert('Erro de comunicação ao salvar configuração da IA.');
	}
}

function updateActiveConvAiUI(conv) {
	const toggleBtn = document.getElementById('aiConvToggleBtn');
	const banner = document.getElementById('aiEscalationBanner');
	const bannerText = document.getElementById('aiEscalationText');
	if (!toggleBtn || !banner) return;

	if (!isMaster || !conv) {
		toggleBtn.style.display = 'none';
		banner.style.display = 'none';
		return;
	}

	toggleBtn.style.display = 'inline-flex';
	if (conv.ai_paused) {
		toggleBtn.textContent = '👤 Modo Humano';
		toggleBtn.style.background = '#b45309';
		toggleBtn.style.color = '#ffffff';
	} else {
		toggleBtn.textContent = '🤖 IA Ativa';
		toggleBtn.style.background = '#0f766e';
		toggleBtn.style.color = '#ffffff';
	}

	if (conv.ai_paused && conv.ai_escalation_reason) {
		bannerText.textContent = '⚠️ IA encaminhou para humano: ' + conv.ai_escalation_reason;
		banner.style.display = 'flex';
	} else {
		banner.style.display = 'none';
	}
}

async function toggleAiForActiveConversation(forcePaused = null) {
	if (!activeUserId) return;
	const conv = conversations.find(c => String(c.user_id) === String(activeUserId));
	const nextPaused = (forcePaused !== null) ? forcePaused : !(conv && conv.ai_paused);

	try {
		const resp = await fetch(`/admin/chat/api/ai-conversation/${activeUserId}`, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'Accept': 'application/json',
				'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
			},
			body: JSON.stringify({
				paused: nextPaused,
				reason: nextPaused ? 'Pausada manualmente pela atendente.' : null
			})
		});
		const data = await resp.json();
		if (data.success && conv) {
			conv.ai_paused = !!data.state.paused;
			conv.ai_escalation_reason = data.state.reason || null;
			updateActiveConvAiUI(conv);
			renderConversations();
		}
	} catch (e) {
		alert('Erro ao atualizar estado da IA nesta conversa.');
	}
}

async function requestAiSuggestion() {
	if (!activeUserId) return;
	const btn = document.getElementById('aiSuggestBtn');
	const banner = document.getElementById('aiSuggestBanner');
	const statusEl = document.getElementById('aiSuggestStatus');
	const input = document.getElementById('messageInput');

	const origHtml = btn.innerHTML;
	btn.disabled = true;
	btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> <span>Pensando...</span>';
	banner.style.display = 'flex';
	banner.style.background = '#eef2ff';
	banner.style.color = '#1e1b4b';
	statusEl.textContent = '✨ Consultando sacolinha, carteira, pedidos e histórico real...';

	try {
		const resp = await fetch(`/admin/chat/api/ai-suggest/${activeUserId}`, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'Accept': 'application/json',
				'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
			}
		});
		const data = await resp.json();
		if (data.success && data.reply) {
			input.value = data.reply;
			input.dispatchEvent(new Event('input'));
			input.focus();

			const toolsList = (data.tools_used || []).map(t => t.tool).join(', ');
			if (data.escalated) {
				banner.style.background = '#fef3c7';
				banner.style.color = '#92400e';
				statusEl.textContent = `⚠️ Atenção humana recomendada (${data.escalation_reason || 'caso sensível'}) • Sugestão pronta abaixo (${data.model_used})`;
			} else {
				banner.style.background = '#ecfdf5';
				banner.style.color = '#065f46';
				statusEl.textContent = `✅ Sugestão pronta (${data.model_used}${toolsList ? ' • tools: ' + toolsList : ''}) — revise e clique em Enviar.`;
			}
		} else {
			banner.style.background = '#fef2f2';
			banner.style.color = '#991b1b';
			statusEl.textContent = '❌ ' + (data.error || 'Não foi possível gerar sugestão.');
		}
	} catch (e) {
		banner.style.background = '#fef2f2';
		banner.style.color = '#991b1b';
		statusEl.textContent = '❌ Erro de comunicação ao consultar IA.';
	} finally {
		btn.disabled = false;
		btn.innerHTML = origHtml;
	}
}
</script>

<!-- Modal Configuração do Assistente IA do Chat (Exclusivo Matriz) -->
<div id="aiConfigModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.65); z-index:10050; align-items:center; justify-content:center; padding:16px;">
	<div style="background:#ffffff; color:#111827; border-radius:14px; width:100%; max-width:440px; padding:20px; box-shadow:0 20px 50px rgba(0,0,0,0.3);">
		<div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; border-bottom:1px solid #e5e7eb; padding-bottom:10px;">
			<h5 style="margin:0; font-weight:700; color:#111827; display:flex; align-items:center; gap:8px;">
				<img src="/images/mani-avatar.jpg" alt="Mani da Mania" style="width:32px; height:32px; border-radius:50%; object-fit:cover; border:2px solid #f472b6;">
				<span>Mani da Mania</span>
			</h5>
			<button type="button" onclick="closeAiConfigModal()" style="background:transparent; border:none; color:#374151; font-size:1.3rem; font-weight:700; cursor:pointer;">×</button>
		</div>
		<div style="display:flex; flex-direction:column; gap:12px;">
			<div>
				<label style="display:block; font-size:0.82rem; font-weight:700; color:#1f2937; margin-bottom:4px;">Modo de Operação</label>
				<select id="aiModeSelect" class="form-select form-select-sm" style="background:#ffffff; color:#111827; border-color:#cbd5e1;">
					<option value="off">Desligado (apenas botão "Sugerir IA" manual)</option>
					<option value="test">Modo Teste (responde automático só no telefone de teste)</option>
					<option value="auto">Piloto Automático (responde clientes da Matriz em 6s)</option>
				</select>
			</div>
			<div>
				<label style="display:block; font-size:0.82rem; font-weight:700; color:#1f2937; margin-bottom:4px;">Telefone de Teste (para Modo Teste)</label>
				<input id="aiTestPhoneInput" type="text" class="form-control form-control-sm" placeholder="5548984136870" style="background:#ffffff; color:#111827; border-color:#cbd5e1;">
			</div>
			<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
				<div>
					<label style="display:block; font-size:0.82rem; font-weight:700; color:#1f2937; margin-bottom:4px;">Modelo IA</label>
					<select id="aiModelSelect" class="form-select form-select-sm" style="background:#ffffff; color:#111827; border-color:#cbd5e1;">
						<option value="gemini-2.5-flash">Gemini 2.5 Flash (Rápido e estável - Recomendado)</option>
						<option value="gemini-3.8-flash">Gemini 3.8 Flash (Mais novo)</option>
						<option value="gemini-3.1-pro-preview">Gemini 3.1 Pro (Máxima precisão)</option>
					</select>
				</div>
				<div>
					<label style="display:block; font-size:0.82rem; font-weight:700; color:#1f2937; margin-bottom:4px;">Pausa após humana (min)</label>
					<input id="aiCooldownInput" type="number" min="5" max="240" class="form-control form-control-sm" value="30" style="background:#ffffff; color:#111827; border-color:#cbd5e1;">
				</div>
			</div>
			<div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px; font-size:0.78rem; color:#334155;">
				<strong>Travas ativas:</strong> nunca inventa preços/rastreios, cota frete real no Melhor Envio, agrupa mensagens seguidas (6s), pausa automaticamente quando uma humana responde e escala para humano em retiradas de peça, reclamações, áudios ou link de cartão.
			</div>
			<div style="display:flex; justify-content:flex-end; gap:8px; margin-top:4px;">
				<button type="button" onclick="closeAiConfigModal()" style="background:#e5e7eb; color:#111827; border:none; border-radius:8px; padding:7px 14px; font-weight:600; font-size:0.85rem; cursor:pointer;">Cancelar</button>
				<button type="button" onclick="saveAiConfig()" style="background:#4f46e5; color:#ffffff; border:none; border-radius:8px; padding:7px 16px; font-weight:700; font-size:0.85rem; cursor:pointer;">Salvar</button>
			</div>
		</div>
	</div>
</div>

<!-- Lightbox Modal para Anexos -->
<div id="mediaViewerModal" class="fixed inset-0 z-[10000] hidden flex items-center justify-center p-4 bg-black/85" style="position: fixed; inset: 0; background: rgba(0,0,0,0.85); display: none; align-items: center; justify-content: center; z-index: 10000; padding: 20px;">
	<div class="position-relative w-100 h-100 d-flex flex-column align-items-center justify-content-center">
		<!-- Botão de Download -->
		<a id="downloadMediaBtn" href="#" target="_blank" class="btn btn-dark rounded-circle position-absolute" style="top: 10px; right: 64px; z-index: 10001; width: 44px; height: 44px; display: flex; align-items: center; justify-content: center;" title="Baixar arquivo">
			<i class="bi bi-download text-white"></i>
		</a>
		<!-- Botão de Fechar -->
		<button id="closeMediaViewer" type="button" class="btn btn-dark rounded-circle position-absolute" style="top: 10px; right: 10px; z-index: 10001; width: 44px; height: 44px; display: flex; align-items: center; justify-content: center;">
			<i class="bi bi-x-lg text-white"></i>
		</button>
		<!-- Conteúdo dinâmico -->
		<div id="mediaViewerContent" class="w-100 h-100 d-flex align-items-center justify-content-center" style="max-height: 90vh;"></div>
	</div>
</div>

</body>
</html>