    <?php if (!empty($acoesLaterais) && !empty($pageAction)): ?>
    </div>
    <aside class="pagina-acoes-lateral"><div class="titulo">Ações</div><?= $pageAction ?></aside>
    </div>
    <?php endif; ?>
    <?php if (empty($layoutEmbutido) && empty($semRodapePagina)): ?>
    <div class="pagina-rodape d-flex justify-content-between">
        <span><?= e(nomeSistema()) ?> · <?= date('Y') ?></span>
        <?php if ($versao = versaoSistema()): ?><span title="Versão do sistema<?= $versao['data'] ? ' · ' . e($versao['data']) : '' ?>">v<?= e($versao['numero']) ?></span><?php endif; ?>
    </div>
    <?php endif; ?>
</main>
<style>
.topnav-sino { position: relative; }

.sino-badge {
    position: absolute;
    top: -2px;
    right: -4px;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 999px;
    background: #dc3545;
    color: #fff;
    font-size: 10.5px;
    font-weight: 700;
    line-height: 1;
    box-shadow: 0 0 0 2px #fff;
}

.painel-alertas {
    width: 370px;
    max-height: 440px;
    overflow-y: auto;
    padding: 0;
}

.alertas-cabecalho {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .5rem;
    padding: .7rem .9rem;
    border-bottom: 1px solid var(--border);
    font-weight: 700;
    font-size: .85rem;
    position: sticky;
    top: 0;
    background: #fff;
    z-index: 1;
}

.alertas-vazio {
    padding: 2rem 1rem;
    text-align: center;
    color: var(--text-muted);
    font-size: .87rem;
}

.alertas-vazio i { font-size: 1.6rem; display: block; margin-bottom: .4rem; }

.alerta-item {
    display: flex;
    align-items: flex-start;
    gap: .65rem;
    padding: .7rem .9rem;
    border-bottom: 1px solid var(--border);
    text-decoration: none;
    color: inherit;
}

.alerta-item:hover { background: var(--bg); }
.alerta-item.nao-lida { background: var(--accent-soft); }
.alerta-item.nao-lida:hover { filter: brightness(.98); }

.alerta-icone {
    width: 32px;
    height: 32px;
    flex: none;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: var(--bg);
    color: var(--accent);
    font-size: .95rem;
}


.alerta-corpo { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1; }
.alerta-titulo { font-size: .85rem; font-weight: 600; line-height: 1.25; }
.alerta-descricao { font-size: .78rem; color: var(--text-muted); }
.alerta-tempo { font-size: .72rem; color: var(--text-muted); }

.alerta-ponto {
    display: block;
    width: 9px;
    height: 9px;
    border-radius: 50%;
    border: 2px solid var(--accent);
    background: transparent;
}
.alerta-item.nao-lida .alerta-ponto { background: var(--accent); }

/* Bolinha de cada alerta: clicar alterna lida / não lida (sem abrir o link). */
.alerta-marcar {
    flex: none;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    margin: -.1rem -.35rem 0 0;
    border-radius: 50%;
    cursor: pointer;
    opacity: .45;
}
.alerta-item.nao-lida .alerta-marcar, .alerta-item:hover .alerta-marcar { opacity: 1; }
.alerta-marcar:hover { background: var(--border); }
</style>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function atualizarBadgeAlertas(naoLidas) {
    let badge = document.getElementById('sino-badge');
    if (!badge && naoLidas > 0) {
        badge = document.createElement('span');
        badge.className = 'sino-badge';
        badge.id = 'sino-badge';
        document.querySelector('.topnav-sino')?.appendChild(badge);
    }
    if (!badge) return;

    if (naoLidas > 0) {
        badge.textContent = naoLidas > 99 ? '99+' : naoLidas;
    } else {
        badge.remove();
    }
}

// Bolinha do alerta: marca como lida ou volta para não lida, sem abrir o link.
function alternarAlertaLido(ev, botao) {
    ev.preventDefault();
    ev.stopPropagation();
    const item = botao.closest('.alerta-item');
    const naoLida = !item.classList.contains('nao-lida');
    const corpo = new URLSearchParams({ id: item.dataset.id });
    if (naoLida) corpo.set('nao_lida', '1');
    fetch('/notificacoes/marcar_lida.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: corpo.toString(),
    })
        .then((r) => r.json())
        .then((data) => {
            if (!data.sucesso) return;
            item.classList.toggle('nao-lida', naoLida);
            botao.title = naoLida ? 'Marcar como lida' : 'Marcar como não lida';
            atualizarBadgeAlertas(data.nao_lidas);
        })
        .catch(() => {});
}

function marcarAlertaLido(id) {
    // O link segue navegando normalmente; a marcação vai junto.
    const corpo = new URLSearchParams({ id: id });
    fetch('/notificacoes/marcar_lida.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: corpo.toString(),
        keepalive: true,
    }).catch(() => {});
}

// lidas = true: todos lidos; false: todos voltam a não lidos.
function marcarTodosAlertas(lidas) {
    fetch('/notificacoes/marcar_lida.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: lidas ? 'todas=1' : 'todas=1&nao_lida=1',
    })
        .then((r) => r.json())
        .then((data) => {
            if (!data.sucesso) return;
            atualizarBadgeAlertas(data.nao_lidas);
            document.querySelectorAll('.alerta-item').forEach(function (item) {
                item.classList.toggle('nao-lida', !lidas);
                const marcar = item.querySelector('.alerta-marcar');
                if (marcar) marcar.title = lidas ? 'Marcar como não lida' : 'Marcar como lida';
            });
        })
        .catch(() => {});
}
</script>
<script src="/assets/js/filtro-periodo.js"></script>
<script src="/assets/js/validar-documento.js"></script>
<script src="<?= e(assetUrl('/assets/js/mascaras.js')) ?>"></script>
<script src="<?= e(assetUrl('/assets/js/imprimir-lista.js')) ?>"></script>
<script src="/assets/js/escapar-html.js"></script>
<script src="/assets/js/csrf.js"></script>
<script src="<?= e(assetUrl('/assets/js/ver-cpf.js')) ?>"></script>
<script>
(function () {
    let restante = <?= (int) sessaoSegundosRestantes() ?>;
    const elValor = document.getElementById('sessao-timer-valor');
    const elBadge = document.getElementById('topnav-sessao-timer');

    function formatar(segundos) {
        const m = Math.floor(segundos / 60);
        const s = segundos % 60;
        return String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
    }

    function renderizar() {
        if (!elValor) return;
        elValor.textContent = formatar(restante);
        if (elBadge) elBadge.classList.toggle('topnav-sessao-alerta', restante <= 60);
    }

    setInterval(function () {
        restante = Math.max(0, restante - 1);
        renderizar();

        if (restante === 0) {
            // Não decide sozinho que a sessão expirou (uma requisição AJAX
            // recente pode já ter renovado no servidor) — só recarrega, e
            // quem confirma de verdade é o exigirLogin() do PHP.
            location.reload();
        }
    }, 1000);

    renderizar();

    // Exposto para outras telas: qualquer ação que renove a sessão no
    // servidor (ex.: adicionar item num pedido longo) chama isto para o
    // contador visual não zerar e recarregar a página à toa, derrubando
    // o que ainda não foi salvo.
    window.renovarContadorSessao = function (segundos) {
        if (typeof segundos === 'number') {
            restante = segundos;
            renderizar();
        }
    };
})();

// Faz uma chamada leve ao servidor só para renovar a sessão (atualiza
// "última atividade") sem recarregar a página — usada em telas onde o
// usuário pode ficar digitando por muito tempo sem navegar (ex.: montando
// um pedido longo em Vendas/Compras) e perderia tudo se a sessão expirasse.
// Troca o tema (claro/escuro) e salva no usuário — cada um escolhe o dele,
// vale em qualquer aparelho que ele logar depois.
function alternarTema() {
    const atual = document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
    const novo = atual === 'dark' ? 'claro' : 'escuro';

    fetch('/usuarios/tema.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: 'tema=' + novo,
    })
        .then((r) => r.json())
        .then((data) => {
            if (data && data.sucesso) {
                location.reload();
            }
        })
        .catch(() => {});
}

function manterSessaoViva() {
    fetch('/sessao/manter.php', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then((r) => r.json())
        .then((data) => {
            if (data && data.sucesso && window.renovarContadorSessao) {
                window.renovarContadorSessao(data.restante);
            }
        })
        .catch(() => {});
}
</script>
<?php
// Administrador: avisa uma vez por sessão se a renovação automática do
// certificado do Itaú falhou ou se o certificado venceu.
if (usuarioLogado() && usuarioEhAdmin() && empty($_SESSION['aviso_certificado_mostrado'])):
    $problemasCertificado = getDB()->query(
        "SELECT id, apelido, api_certificado_validade, api_certificado_renovacao_erro FROM contas_bancarias
         WHERE integracao = 'itau' AND ativo = 1 AND api_ambiente = 'producao' AND api_certificado_validade IS NOT NULL
           AND (api_certificado_validade < CURDATE()
                OR (api_certificado_renovacao_erro IS NOT NULL AND api_certificado_validade <= CURDATE() + INTERVAL 30 DAY))"
    )->fetchAll();
    $_SESSION['aviso_certificado_mostrado'] = true;
    if ($problemasCertificado): ?>
<div class="modal fade" id="modal-aviso-certificado" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-danger">
            <div class="modal-header bg-danger-subtle">
                <h5 class="modal-title"><i class="bi bi-shield-exclamation"></i> Certificado do Itaú</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <?php foreach ($problemasCertificado as $pc): $vencido = $pc['api_certificado_validade'] < date('Y-m-d'); ?>
                    <div class="mb-3">
                        <div class="fw-semibold"><?= e($pc['apelido']) ?> — <?= $vencido ? 'certificado VENCIDO em ' : 'vence em ' ?><?= formatDate($pc['api_certificado_validade']) ?></div>
                        <?php if ($pc['api_certificado_renovacao_erro']): ?>
                            <div class="small">Houve uma <strong>falha na renovação automática</strong>: <?= e($pc['api_certificado_renovacao_erro']) ?></div>
                        <?php endif; ?>
                        <div class="small text-muted mt-1">
                            <?= $vencido ? 'Enquanto não instalar um novo, boletos e Pix não são gerados.' : 'O sistema tenta de novo todo dia.' ?>
                            Para resolver: peça ao Itaú (implantação) o <strong>token temporário</strong> e use "Gerar certificado novo" na conta bancária.
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Depois</button>
                <a href="/contas_bancarias/form.php?id=<?= (int) $problemasCertificado[0]['id'] ?>&aba=api#certificado" class="btn btn-danger"><i class="bi bi-key"></i> Abrir a conta bancária</a>
            </div>
        </div>
    </div>
</div>
<script>bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-aviso-certificado')).show();</script>
<?php endif; endif; ?>
<?php
// Post-its que avisam este usuário (includes/postits.php): abrem sozinhos,
// uma vez por login. Falha aqui (ex.: tabela ainda não criada no servidor)
// não pode derrubar a página.
$postitsAvisar = [];
if (usuarioLogado()) {
    try {
        $postitsAvisar = postitsParaAvisarAgora(getDB(), (int) usuarioAtualId(), (int) ($_SESSION['user_perfil_id'] ?? 0));
    } catch (Throwable $e) {
        error_log('Post-its: ' . $e->getMessage());
    }
}
if ($postitsAvisar): ?>
<div class="modal fade" id="modal-postits-aviso" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-sticky"></i> <?= count($postitsAvisar) > 1 ? 'Post-its para você' : 'Post-it para você' ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body d-flex flex-column gap-3">
                <?php foreach ($postitsAvisar as $pa):
                    $linkPostit = $pa['matricula_id'] ? '/matriculas/visualizar.php?id=' . (int) $pa['matricula_id'] : '/alunos/form.php?id=' . (int) $pa['aluno_id']; ?>
                    <div class="border rounded p-3" style="<?= e(postitEstilo($pa['cor'])) ?>" data-postit-aviso="<?= (int) $pa['id'] ?>">
                        <div class="fw-semibold mb-1"><i class="bi bi-person"></i> <?= e($pa['aluno_nome']) ?><?= $pa['matricula_nome'] ? ' <span class="fw-normal small">· ' . e($pa['matricula_nome']) . '</span>' : '' ?></div>
                        <div style="word-break:break-word"><?= nl2br(e($pa['texto'])) ?></div>
                        <div class="small mt-2" style="opacity:.8"><?= e($pa['usuario_nome']) ?> · <?= formatDateTime($pa['criado_em']) ?></div>
                        <div class="d-flex flex-wrap gap-2 mt-2">
                            <a href="<?= e($linkPostit) ?>" class="btn btn-sm btn-dark"><i class="bi bi-box-arrow-up-right"></i> Abrir <?= $pa['matricula_id'] ? 'a matrícula' : 'o aluno' ?></a>
                            <button type="button" class="btn btn-sm btn-outline-dark" onclick="acaoPostitAviso(this, 'resolver')"><i class="bi bi-check2-circle"></i> Resolvido</button>
                            <?php if ($pa['repeticao'] !== 'uma_vez'): ?>
                                <button type="button" class="btn btn-sm btn-link link-dark" onclick="acaoPostitAviso(this, 'dispensar')">Não me avisar mais</button>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Fechar</button>
            </div>
        </div>
    </div>
</div>
<script>
// Resolver ou "não me avisar mais" sem sair da página: o cartão vira a
// resposta do servidor.
function acaoPostitAviso(botao, acao) {
    const cartao = botao.closest('[data-postit-aviso]');
    const corpo = new URLSearchParams({ id: cartao.dataset.postitAviso, acao: acao });
    botao.disabled = true;
    fetch('/alunos/postit_acao.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: corpo.toString(),
    })
        .then((r) => r.json())
        .then((r) => {
            const aviso = document.createElement('div');
            aviso.className = 'small mt-2 fw-semibold';
            aviso.textContent = r.mensagem || 'Não foi possível.';
            cartao.querySelectorAll('button').forEach((b) => b.remove());
            cartao.appendChild(aviso);
        })
        .catch(() => { botao.disabled = false; });
}
bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-postits-aviso')).show();
</script>
<?php endif; ?>
</body>
</html>
