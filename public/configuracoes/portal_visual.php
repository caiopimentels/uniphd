<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirPortal();

// Portal › Site do portal: o editor visual. A página de verdade à direita e
// o painel à esquerda (páginas, blocos, aparência). Clicar num bloco da
// prévia abre a edição dele no painel; o que é digitado aparece na prévia na
// hora (rascunho na sessão, ver rascunhosPortalAtivos) e só vai para o site
// ao salvar. As ações (ordem, esconder, excluir, ocultar página, modelo de
// vendas) ficam em portal.php.
//   GET               → a tela
//   GET lista=1       → blocos da página (JSON) para o painel
//   POST descartar=1  → joga fora os rascunhos (saiu da edição sem salvar)
$pdo = getDB();
$paginas = paginasPortal($pdo);
$pagina = buscarPaginaPortal($pdo, 'id', (int) ($_GET['pagina'] ?? 0)) ?? buscarPaginaPortal($pdo, 'chave', 'inicio');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['descartar'])) {
    descartarRascunhosPortal();
    responderJson(['ok' => true]);
}

$tipos = tiposBlocoPortal();
$blocos = blocosPagina($pdo, (int) $pagina['id'], null, false);
if (!empty($_GET['lista'])) {
    $hoje = date('Y-m-d');
    responderJson(['blocos' => array_map(fn ($b) => [
        'id' => (int) $b['id'],
        'tipo' => $b['tipo'],
        'nome' => $tipos[$b['tipo']][0] ?? $b['tipo'],
        'icone' => $tipos[$b['tipo']][1] ?? 'bi-square',
        'titulo' => $b['titulo'] ?: ($tipos[$b['tipo']][0] ?? $b['tipo']),
        'regiao' => $b['regiao'],
        'ativo' => (bool) $b['ativo'] && !(($b['exibir_de'] && $b['exibir_de'] > $hoje) || ($b['exibir_ate'] && $b['exibir_ate'] < $hoje)),
        'escondido' => !$b['ativo'],
        'publico' => $b['publico'] !== 'todos' ? publicosBlocoPortal()[$b['publico']] : '',
        'sem_imagem' => in_array($b['tipo'], ['banner', 'depoimentos'], true) && !$b['imagens'],
    ], $blocos)]);
}

// Endereço da prévia.
$urlPrevia = urlPaginaPortal($pagina);
if ($pagina['chave'] === 'turma') {
    $primeira = turmasAbertasPortal($pdo)[0] ?? null;
    $urlPrevia = $primeira ? '/portal/turma.php?id=' . (int) $primeira['id'] : null;
}
$semPrevia = in_array($pagina['chave'], ['meus_cursos', 'financeiro', 'calendario', 'certificados'], true);
$temPrevia = $urlPrevia && !$semPrevia;
$regioes = $pagina['tipo'] === 'sistema' ? ['topo' => 'Antes do conteúdo da tela', 'fim' => 'Depois do conteúdo da tela'] : ['topo' => 'Blocos da página'];
$semModeloVendas = $pagina['tipo'] === 'inicio' && !array_filter($blocos, fn ($b) => $b['tipo'] === 'diferenciais');
// Começa sem rascunho velho de outra visita.
descartarRascunhosPortal();

$pageTitle = 'Site do portal';
$pageBreadcrumb = 'Portal';
$activeMenu = 'portal';
$pageAction = '<a href="/portal/index.php" target="_blank" class="btn btn-outline-secondary"><i class="bi bi-box-arrow-up-right"></i> Abrir o portal</a>';
$semRodapePagina = true;
require __DIR__ . '/../../includes/layout_header.php';
?>
<style>
    .ep { display: grid; grid-template-columns: 380px minmax(0, 1fr); gap: 16px; height: 640px; }
    .ep-painel, .ep-palco { background: var(--surface); border: 1px solid var(--border); border-radius: 12px; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
    .ep-cabeca { padding: 12px 14px; border-bottom: 1px solid var(--border); display: flex; align-items: center; gap: 8px; min-height: 56px; }
    .ep-cabeca .nome { font-weight: 600; flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .ep-corpo { flex: 1; overflow-y: auto; min-height: 0; }
    .ep-vista { display: none; flex-direction: column; flex: 1; min-height: 0; }
    .ep-vista.ativa { display: flex; }
    .ep-vista iframe { width: 100%; height: 100%; border: 0; display: block; }
    .ep-rodape { border-top: 1px solid var(--border); padding: 10px 12px; display: flex; gap: 8px; }
    .ep-rodape .btn { flex: 1; }
    .ep-regiao { font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--text-subtle); padding: 14px 14px 6px; }
    .ep-bloco { display: flex; align-items: center; gap: 10px; padding: 9px 10px 9px 6px; margin: 0 8px 4px; border-radius: 10px; border: 1px solid transparent; cursor: pointer; }
    .ep-bloco:hover { border-color: var(--border); background: var(--hover-bg); }
    .ep-bloco.selecionado { border-color: var(--accent); background: var(--accent-soft); }
    .ep-bloco.apagado { opacity: .5; }
    .ep-bloco .arrastar { color: var(--text-subtle); cursor: grab; padding: 0 2px; }
    .ep-bloco .icone { width: 32px; height: 32px; border-radius: 8px; background: var(--hover-bg); display: flex; align-items: center; justify-content: center; color: var(--accent-dark); flex: none; }
    .ep-bloco .texto { flex: 1; min-width: 0; }
    .ep-bloco .texto .t { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ep-bloco .texto .s { font-size: .78rem; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ep-bloco .acao { border: 0; background: none; color: var(--text-muted); padding: 4px 6px; border-radius: 6px; }
    .ep-bloco .acao:hover { background: var(--border); color: var(--text); }
    .ep-bloco.sortable-ghost { opacity: .3; }
    .ep-adicionar { display: block; width: calc(100% - 16px); margin: 6px 8px 10px; border: 2px dashed var(--border-strong); background: transparent; border-radius: 10px; padding: 9px; color: var(--accent-dark); font-weight: 600; }
    .ep-adicionar:hover { border-color: var(--accent); background: var(--accent-soft); }
    .ep-conteudo-tela { margin: 4px 8px; padding: 10px; border-radius: 10px; border: 1px dashed var(--border-strong); color: var(--text-muted); font-size: .8rem; text-align: center; }
    .ep-tipos { display: grid; gap: 6px; padding: 10px; }
    .ep-tipo { display: flex; gap: 10px; align-items: flex-start; padding: 10px; border: 1px solid var(--border); border-radius: 10px; cursor: pointer; background: transparent; text-align: left; width: 100%; color: inherit; }
    .ep-tipo:hover { border-color: var(--accent); background: var(--accent-soft); }
    .ep-tipo i { font-size: 1.3rem; color: var(--accent); }
    .ep-tipo small { color: var(--text-muted); display: block; line-height: 1.3; margin-top: 2px; }
    .ep-ferramentas { padding: 8px 12px; border-bottom: 1px solid var(--border); display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .ep-ferramentas .form-select { width: auto; }
    .ep-dispositivos .btn.ativo { background: var(--accent); border-color: var(--accent); color: #fff; }
    .ep-palco-area { flex: 1; position: relative; overflow: hidden; background: var(--hover-bg); }
    .ep-moldura { position: absolute; top: 14px; background: #fff; box-shadow: 0 10px 34px rgba(0,0,0,.18); border-radius: 8px; overflow: hidden; transform-origin: top left; }
    .ep-moldura.celular { border-radius: 30px; border: 9px solid #1f2937; }
    .ep-moldura iframe { border: 0; display: block; width: 100%; height: 100%; }
    .ep-carregando { position: absolute; top: 22px; right: 22px; z-index: 5; background: var(--text); color: var(--surface); font-size: .75rem; padding: 4px 10px; border-radius: 999px; opacity: 0; transition: opacity .2s; }
    .ep-carregando.visivel { opacity: .85; }
    .ep-sem-previa { margin: auto; max-width: 420px; text-align: center; color: var(--text-muted); padding: 40px 20px; }
    @media (max-width: 991px) { .ep { grid-template-columns: 1fr; height: auto; } .ep-palco { display: none; } .ep-painel { height: 75vh; } }
</style>

<div class="ep" id="ep">
    <aside class="ep-painel">
        <!-- Lista de blocos da página -->
        <div class="ep-vista ativa" id="vista-lista">
            <div class="ep-cabeca">
                <select class="form-select form-select-sm" onchange="location = '?pagina=' + this.value" title="Página ou tela do portal">
                    <optgroup label="Páginas do site">
                        <?php foreach ($paginas as $p): if ($p['tipo'] === 'sistema') continue; ?><option value="<?= (int) $p['id'] ?>" <?= (int) $p['id'] === (int) $pagina['id'] ? 'selected' : '' ?>><?= e($p['titulo']) ?><?= $p['ativo'] ? '' : ' (oculta)' ?></option><?php endforeach; ?>
                    </optgroup>
                    <optgroup label="Telas do portal">
                        <?php foreach ($paginas as $p): if ($p['tipo'] !== 'sistema') continue; ?><option value="<?= (int) $p['id'] ?>" <?= (int) $p['id'] === (int) $pagina['id'] ? 'selected' : '' ?>><?= e($p['titulo']) ?><?= $p['ativo'] ? '' : ' (oculta)' ?></option><?php endforeach; ?>
                    </optgroup>
                </select>
                <div class="dropdown">
                    <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown" title="Opções da página"><i class="bi bi-three-dots"></i></button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="/configuracoes/portal_pagina.php"><i class="bi bi-file-earmark-plus"></i> Nova página</a></li>
                        <?php if ($pagina['tipo'] === 'personalizada'): ?>
                            <li><a class="dropdown-item" href="/configuracoes/portal_pagina.php?id=<?= (int) $pagina['id'] ?>"><i class="bi bi-gear"></i> Nome, endereço e menu</a></li>
                        <?php endif; ?>
                        <?php if ($pagina['tipo'] !== 'inicio'): ?>
                            <li><form method="post" action="/configuracoes/portal.php"><input type="hidden" name="pagina" value="<?= (int) $pagina['id'] ?>"><input type="hidden" name="acao" value="alternar_pagina">
                                <button class="dropdown-item"><i class="bi bi-<?= $pagina['ativo'] ? 'eye-slash' : 'eye' ?>"></i> <?= $pagina['ativo'] ? 'Ocultar esta página do portal' : 'Mostrar esta página no portal' ?></button></form></li>
                        <?php endif; ?>
                        <?php if ($semModeloVendas): ?>
                            <li><form method="post" action="/configuracoes/portal.php" id="form-modelo-vendas"><input type="hidden" name="pagina" value="<?= (int) $pagina['id'] ?>"><input type="hidden" name="acao" value="modelo_vendas">
                                <button class="dropdown-item"><i class="bi bi-magic"></i> Montar página de vendas (modelo)</button></form></li>
                        <?php endif; ?>
                        <?php if ($pagina['tipo'] === 'personalizada'): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><form method="post" action="/configuracoes/portal_pagina.php" id="form-excluir-pagina"><input type="hidden" name="id" value="<?= (int) $pagina['id'] ?>"><input type="hidden" name="acao" value="excluir">
                                <button class="dropdown-item text-danger"><i class="bi bi-trash"></i> Excluir esta página</button></form></li>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>
            <?php if (!$pagina['ativo'] && $pagina['tipo'] !== 'inicio'): ?>
                <div class="alert alert-warning py-2 px-3 small m-2 mb-0"><i class="bi bi-eye-slash"></i> Página <strong>oculta</strong>: não aparece no menu nem abre no portal.</div>
            <?php endif; ?>
            <div class="ep-corpo" id="lista"></div>
            <div class="ep-rodape">
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="abrirPainel('/configuracoes/portal_aparencia.php?embed=1', 'Aparência geral')"><i class="bi bi-palette"></i> Aparência</button>
                <a href="/configuracoes/portal_menu.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-menu-button-wide"></i> Menu e rodapé</a>
            </div>
        </div>
        <!-- Escolher o tipo do bloco novo -->
        <div class="ep-vista" id="vista-tipos">
            <div class="ep-cabeca"><button type="button" class="btn btn-sm btn-outline-secondary" onclick="voltarLista()"><i class="bi bi-arrow-left"></i></button><span class="nome">Que bloco adicionar?</span></div>
            <div class="ep-corpo"><div class="ep-tipos">
                <?php foreach ($tipos as $chave => [$rotulo, $icone, $explicacao, $soAluno]): ?>
                    <button type="button" class="ep-tipo" onclick="novoBloco('<?= e($chave) ?>')"><i class="bi <?= e($icone) ?>"></i><span><strong><?= e($rotulo) ?></strong><?= $soAluno ? ' <span class="badge text-bg-info">aluno</span>' : '' ?><small><?= e($explicacao) ?></small></span></button>
                <?php endforeach; ?>
            </div></div>
        </div>
        <!-- Edição de um bloco / da aparência -->
        <div class="ep-vista" id="vista-edicao">
            <div class="ep-cabeca"><button type="button" class="btn btn-sm btn-outline-secondary" onclick="voltarLista(true)" title="Voltar aos blocos (o que não foi salvo é descartado)"><i class="bi bi-arrow-left"></i></button><span class="nome" id="edicao-nome"></span></div>
            <div class="ep-corpo"><iframe id="edicao" title="Edição"></iframe></div>
        </div>
    </aside>

    <section class="ep-palco">
        <div class="ep-ferramentas">
            <span class="fw-semibold"><i class="bi bi-eye"></i> Prévia</span>
            <span class="small text-muted d-none d-xl-inline">— clique num pedaço da página para editar</span>
            <?php if ($temPrevia): ?>
                <select class="form-select form-select-sm ms-auto" id="ver-como" title="Ver como">
                    <option value="visitantes">Como visitante</option>
                    <option value="alunos">Como aluno logado</option>
                </select>
                <div class="btn-group btn-group-sm ep-dispositivos">
                    <button type="button" class="btn btn-outline-secondary ativo" data-dispositivo="computador" title="Computador"><i class="bi bi-display"></i></button>
                    <button type="button" class="btn btn-outline-secondary" data-dispositivo="celular" title="Celular"><i class="bi bi-phone"></i></button>
                </div>
                <a href="<?= e($urlPrevia) ?>" target="_blank" class="btn btn-sm btn-outline-secondary" title="Abrir esta página do portal"><i class="bi bi-box-arrow-up-right"></i></a>
            <?php endif; ?>
        </div>
        <div class="ep-palco-area" id="palco">
            <?php if ($temPrevia): ?>
                <span class="ep-carregando" id="carregando">atualizando…</span>
                <div class="ep-moldura" id="moldura"><iframe id="previa" title="Prévia do portal"></iframe></div>
            <?php else: ?>
                <div class="ep-sem-previa">
                    <i class="bi bi-eye-slash fs-1 d-block mb-2"></i>
                    <?= $semPrevia ? 'Esta tela só abre com um aluno logado, então não tem prévia aqui. Os blocos dela podem ser editados no painel ao lado.' : 'A prévia aparece quando houver uma turma publicada no portal.' ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<?php require __DIR__ . '/../../includes/modal_confirmar.php'; ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.15.2/Sortable.min.js"></script>
<script>
const PAGINA = <?= (int) $pagina['id'] ?>;
const URL_PREVIA = <?= json_encode($temPrevia ? $urlPrevia : null) ?>;
const REGIOES = <?= json_encode($regioes) ?>;
const CONTEUDO_TELA = <?= json_encode($pagina['tipo'] === 'sistema') ?>;
let blocos = [];
let selecionado = null;      // id do bloco em edição (0 = bloco novo)
let regiaoNova = 'topo', posicaoNova = null;
let dispositivo = 'computador';
let publico = 'visitantes';

const esc = (t) => String(t ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const postar = (url, dados) => fetch(url, { method: 'POST', body: new URLSearchParams(dados) });

// O editor ocupa a altura que sobra da janela.
function ajustarAltura() {
    const ep = document.getElementById('ep');
    if (innerWidth < 992) { ep.style.height = ''; return; }
    ep.style.height = Math.max(520, innerHeight - ep.getBoundingClientRect().top - window.scrollY - 18) + 'px';
    ajustarMoldura();
}

// ---- lista de blocos
async function carregarLista() {
    blocos = (await (await fetch('?lista=1&pagina=' + PAGINA)).json()).blocos;
    const lista = document.getElementById('lista');
    lista.innerHTML = '';
    Object.entries(REGIOES).forEach(([regiao, rotulo]) => {
        if (CONTEUDO_TELA && regiao === 'fim') lista.insertAdjacentHTML('beforeend', '<div class="ep-conteudo-tela"><i class="bi bi-window-stack"></i> Conteúdo da tela</div>');
        lista.insertAdjacentHTML('beforeend', `<div class="ep-regiao">${esc(rotulo)}</div>`);
        const grupo = document.createElement('div');
        grupo.className = 'grupo-blocos';
        grupo.dataset.regiao = regiao;
        blocos.filter((b) => b.regiao === regiao).forEach((b) => {
            grupo.insertAdjacentHTML('beforeend', `
                <div class="ep-bloco ${b.ativo ? '' : 'apagado'} ${selecionado === b.id ? 'selecionado' : ''}" data-id="${b.id}">
                    <span class="arrastar" title="Arraste para mudar de lugar"><i class="bi bi-grip-vertical"></i></span>
                    <span class="icone"><i class="bi ${esc(b.icone)}"></i></span>
                    <span class="texto"><div class="t">${esc(b.titulo)}</div><div class="s">${[b.titulo !== b.nome ? b.nome : '', b.publico, b.escondido ? 'escondido' : '', b.sem_imagem ? 'sem imagem' : ''].filter(Boolean).map(esc).join(' · ') || '&nbsp;'}</div></span>
                    <button type="button" class="acao" data-acao="alternar" title="${b.escondido ? 'Mostrar no site' : 'Esconder do site'}"><i class="bi bi-${b.escondido ? 'eye-slash' : 'eye'}"></i></button>
                    <div class="dropdown">
                        <button type="button" class="acao" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' title="Mais"><i class="bi bi-three-dots-vertical"></i></button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><button type="button" class="dropdown-item" data-acao="duplicar"><i class="bi bi-copy"></i> Duplicar</button></li>
                            <li><button type="button" class="dropdown-item" data-acao="antes"><i class="bi bi-arrow-bar-up"></i> Inserir bloco antes</button></li>
                            <li><button type="button" class="dropdown-item" data-acao="depois"><i class="bi bi-arrow-bar-down"></i> Inserir bloco depois</button></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><button type="button" class="dropdown-item text-danger" data-acao="excluir"><i class="bi bi-trash"></i> Excluir</button></li>
                        </ul>
                    </div>
                </div>`);
        });
        lista.appendChild(grupo);
        lista.insertAdjacentHTML('beforeend', `<button type="button" class="ep-adicionar" onclick="escolherTipo('${regiao}', null)"><i class="bi bi-plus-lg"></i> Adicionar bloco</button>`);
    });
    lista.querySelectorAll('.grupo-blocos').forEach((g) => Sortable.create(g, { group: 'blocos', handle: '.arrastar', animation: 150, onEnd: salvarOrdem }));
}
document.getElementById('lista').addEventListener('click', async (ev) => {
    const linha = ev.target.closest('.ep-bloco');
    if (!linha || ev.target.closest('.arrastar') || ev.target.closest('[data-bs-toggle]')) return;
    const id = +linha.dataset.id;
    const b = blocos.find((x) => x.id === id);
    const acao = ev.target.closest('[data-acao]')?.dataset.acao;
    if (acao === 'alternar' || acao === 'duplicar') {
        await postar('/configuracoes/portal.php', { acao, pagina: PAGINA, bloco_id: id });
        await carregarLista(); recarregarPrevia(); return;
    }
    if (acao === 'antes' || acao === 'depois') {
        const daRegiao = blocos.filter((x) => x.regiao === b.regiao);
        const indice = daRegiao.findIndex((x) => x.id === id);
        escolherTipo(b.regiao, acao === 'antes' ? indice : indice + 1); return;
    }
    if (acao === 'excluir') {
        if (!await confirmarNoModal({ titulo: 'Excluir bloco', html: `Excluir <strong>${esc(b.titulo)}</strong>? As imagens dele também serão apagadas.`, botao: 'Excluir', classeBotao: 'btn-danger' })) return;
        await postar('/configuracoes/portal.php', { acao: 'excluir', pagina: PAGINA, bloco_id: id });
        if (selecionado === id) mostrarVista('lista');
        await carregarLista(); recarregarPrevia(); return;
    }
    editarBloco(id);
});
async function salvarOrdem() {
    const dados = new URLSearchParams({ acao: 'ordenar', pagina: PAGINA });
    document.querySelectorAll('.grupo-blocos').forEach((g) => g.querySelectorAll('.ep-bloco').forEach((l) => dados.append(g.dataset.regiao + '[]', l.dataset.id)));
    await fetch('/configuracoes/portal.php', { method: 'POST', body: dados, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    await carregarLista(); recarregarPrevia();
}

// ---- painel: lista, tipos, edição
function mostrarVista(qual) {
    ['lista', 'tipos', 'edicao'].forEach((v) => document.getElementById('vista-' + v).classList.toggle('ativa', v === qual));
}
function abrirPainel(url, nome) {
    document.getElementById('edicao-nome').textContent = nome;
    document.getElementById('edicao').src = url;
    mostrarVista('edicao');
}
async function editarBloco(id) {
    // Trocou de bloco sem salvar: o rascunho do anterior sai da prévia.
    if (selecionado !== null && selecionado !== id) {
        await postar('?pagina=' + PAGINA, { descartar: 1 });
        recarregarPrevia(id);
    }
    selecionado = id;
    const b = blocos.find((x) => x.id === id);
    abrirPainel('/configuracoes/portal_bloco.php?id=' + id + '&embed=1', b ? b.titulo : 'Bloco');
    marcarNaPrevia(id, true);
    document.querySelectorAll('.ep-bloco').forEach((l) => l.classList.toggle('selecionado', +l.dataset.id === id));
}
function escolherTipo(regiao, posicao) {
    regiaoNova = regiao; posicaoNova = posicao;
    mostrarVista('tipos');
}
function novoBloco(tipo) {
    selecionado = 0;
    const pos = posicaoNova === null ? '' : '&posicao=' + posicaoNova;
    abrirPainel(`/configuracoes/portal_bloco.php?tipo=${tipo}&pagina=${PAGINA}&regiao=${regiaoNova}${pos}&embed=1`, 'Novo bloco');
}
async function voltarLista(descartar) {
    if (descartar) {
        await postar('?pagina=' + PAGINA, { descartar: 1 });
        recarregarPrevia();
    }
    selecionado = null;
    document.getElementById('edicao').src = 'about:blank';
    mostrarVista('lista');
    carregarLista();
}
// Chamadas pelas telas do painel (mesmo endereço, então podem chamar aqui).
window.atualizarPrevia = (id) => recarregarPrevia(id ?? selecionado);
window.blocoSalvo = async (id) => {
    if (id) {
        selecionado = id;
        const b = (await (await fetch('?lista=1&pagina=' + PAGINA)).json()).blocos.find((x) => x.id === id);
        if (b) document.getElementById('edicao-nome').textContent = b.titulo;
    }
    carregarLista();
    recarregarPrevia(id);
};

// ---- prévia
const previa = document.getElementById('previa');
const moldura = document.getElementById('moldura');
function urlDaPrevia() {
    const u = new URL(URL_PREVIA, location.origin);
    u.searchParams.set('previa', publico);
    u.searchParams.set('editor', '1');
    return u.pathname + u.search;
}
function ajustarMoldura() {
    if (!moldura) return;
    const palco = document.getElementById('palco');
    const largura = palco.clientWidth - 28, altura = palco.clientHeight - 28;
    if (dispositivo === 'celular') {
        moldura.classList.add('celular');
        moldura.style.width = '408px';
        moldura.style.height = Math.min(altura, 860) + 'px';
        moldura.style.transform = 'none';
        moldura.style.left = Math.max(14, (palco.clientWidth - 408) / 2) + 'px';
        return;
    }
    // Computador: a página em 1280 px, reduzida para caber.
    moldura.classList.remove('celular');
    const escala = Math.min(1, largura / 1280);
    moldura.style.width = '1280px';
    moldura.style.height = (altura / escala) + 'px';
    moldura.style.transform = `scale(${escala})`;
    moldura.style.left = '14px';
}
let rolagemGuardada = 0, recarregando = null;
function recarregarPrevia(id) {
    if (!previa) return;
    clearTimeout(recarregando);
    recarregando = setTimeout(() => {
        try { rolagemGuardada = previa.contentWindow.scrollY; } catch (e) { rolagemGuardada = 0; }
        document.getElementById('carregando').classList.add('visivel');
        previa.dataset.focar = id ?? '';
        previa.src = urlDaPrevia();
    }, 120);
}
function marcarNaPrevia(id, rolar) {
    try {
        const doc = previa.contentDocument;
        doc.querySelectorAll('[data-editor-bloco]').forEach((s) => s.classList.toggle('editor-selecionado', +s.dataset.editorBloco === id));
        const alvo = doc.querySelector(`[data-editor-bloco="${id}"]`);
        if (alvo && rolar) alvo.scrollIntoView({ block: 'center', behavior: 'smooth' });
    } catch (e) {}
}
if (previa) {
    previa.addEventListener('load', () => {
        document.getElementById('carregando').classList.remove('visivel');
        let doc;
        try { doc = previa.contentDocument; } catch (e) { return; }
        if (!doc || !doc.head) return;
        // Contorno e nome do bloco ao passar o mouse; clicar abre a edição.
        const cor = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim() || '#2563eb';
        const estilo = doc.createElement('style');
        estilo.textContent = `
            [data-editor-bloco] { position: relative; cursor: pointer; }
            [data-editor-bloco]::after { content: attr(data-editor-nome); position: absolute; top: -12px; left: 10px; z-index: 30; font: 600 12px/1 Inter, system-ui, sans-serif;
                background: ${cor}; color: #fff; padding: 6px 9px; border-radius: 6px; opacity: 0; transition: opacity .15s; pointer-events: none; }
            [data-editor-bloco]:hover { outline: 2px dashed ${cor}; outline-offset: 4px; }
            [data-editor-bloco]:hover::after, [data-editor-bloco].editor-selecionado::after { opacity: 1; }
            [data-editor-bloco].editor-selecionado { outline: 3px solid ${cor}; outline-offset: 4px; }
            .revelar { opacity: 1 !important; transform: none !important; }`;
        doc.head.appendChild(estilo);
        doc.addEventListener('click', (ev) => {
            const bloco = ev.target.closest('[data-editor-bloco]');
            // Na prévia nada navega: clicar escolhe o bloco.
            if (ev.target.closest('a, button, form')) ev.preventDefault();
            if (bloco) { ev.preventDefault(); ev.stopPropagation(); editarBloco(+bloco.dataset.editorBloco); }
        }, true);
        doc.addEventListener('submit', (ev) => ev.preventDefault(), true);
        previa.contentWindow.scrollTo(0, rolagemGuardada);
        const focar = previa.dataset.focar;
        if (focar !== '' && focar !== undefined) marcarNaPrevia(+focar, false);
        else if (selecionado !== null) marcarNaPrevia(selecionado, false);
    });
    document.querySelectorAll('[data-dispositivo]').forEach((b) => b.addEventListener('click', () => {
        dispositivo = b.dataset.dispositivo;
        document.querySelectorAll('[data-dispositivo]').forEach((x) => x.classList.toggle('ativo', x === b));
        ajustarMoldura();
    }));
    document.getElementById('ver-como').addEventListener('change', (ev) => { publico = ev.target.value; recarregarPrevia(); });
    previa.src = urlDaPrevia();
}
addEventListener('resize', ajustarAltura);
ajustarAltura();
carregarLista();

// Confirmações das opções da página (sem o confirm() do navegador).
document.getElementById('form-modelo-vendas')?.addEventListener('submit', async (ev) => {
    const form = ev.currentTarget;
    if (form.dataset.ok) return;
    ev.preventDefault();
    if (await confirmarNoModal({ titulo: 'Montar página de vendas', botao: 'Montar agora',
        html: 'Vão entrar <strong>5 blocos novos</strong> no Início, depois das turmas: diferenciais, pós-graduação, a prática, a UniPHD e a chamada final. Só para visitantes; dá para editar ou excluir cada um depois.' })) { form.dataset.ok = '1'; form.submit(); }
});
document.getElementById('form-excluir-pagina')?.addEventListener('submit', async (ev) => {
    const form = ev.currentTarget;
    if (form.dataset.ok) return;
    ev.preventDefault();
    if (await confirmarNoModal({ titulo: 'Excluir página', botao: 'Excluir', classeBotao: 'btn-danger',
        html: <?= json_encode('Excluir a página <strong>' . e($pagina['titulo']) . '</strong>? Os blocos e as imagens dela também serão apagados.') ?> })) { form.dataset.ok = '1'; form.submit(); }
});
</script>
<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>
