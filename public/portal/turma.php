<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirTelaPortal('turma');

$pdo = getDB();
expirarInscricoesPortal($pdo);
$turma = turmasAbertasPortal($pdo, (int) ($_GET['id'] ?? 0))[0] ?? null;
if (!$turma) {
    flash('warning', 'Esta turma não está com inscrições abertas.');
    redirect('/portal/turmas.php');
}

$restam = (int) $turma['vagas_site'];
$modulos = modulosDoCurso($pdo, (int) $turma['curso_id']);
$parcelas = numParcelasPortal($turma);
$minhaMatricula = null;
if (alunoLogado()) {
    $stmt = $pdo->prepare("SELECT * FROM matriculas WHERE turma_id = ? AND aluno_id = ? AND status <> 'cancelada' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$turma['id'], alunoAtualId()]);
    $minhaMatricula = $stmt->fetch() ?: null;
}
$taxa = (float) $turma['portal_taxa_matricula'];
$valorTotal = valorTotalTurma($turma);
$mensalidade = mensalidadeDoTotal($valorTotal, $parcelas);
// À vista e/ou a prazo, conforme o que a turma mostra no portal.
$modalidades = modalidadesPortal($turma);
$temPrazo = in_array('prazo', $modalidades, true);
$valorAvista = in_array('avista', $modalidades, true) ? valorAvistaTurma($turma) : null;
if (!$temPrazo) {
    // Só à vista: o curso é uma parcela com o preço à vista.
    [$valorTotal, $parcelas, $mensalidade] = [$valorAvista, 1, $valorAvista];
}
// Mensalidades no cartão/dinheiro: o aluno paga na secretaria.
$formaMensalidadeSecretaria = formaPagaNaSecretaria($pdo, ($turma['forma_mensalidade_id'] ?? null) ? (int) $turma['forma_mensalidade_id'] : null);
$pagaNaInscricao = $turma['portal_modo_vaga'] !== 'inscricao' && ($taxa > 0 || $mensalidade > 0);
// O pagamento que confirma (matrícula ou, sem ela, a 1ª mensalidade) é feito na secretaria?
$confirmaNaSecretaria = formaPagaNaSecretaria($pdo, (int) ($taxa > 0 ? $turma['portal_forma_pagamento_id'] : ($turma['forma_mensalidade_id'] ?: $turma['portal_forma_pagamento_id'])) ?: null);
$prazoDias = max(1, (int) $turma['portal_prazo_pagamento_dias']);
// Link de divulgação com cupom (turma.php?id=X&cupom=CODIGO): já vem preenchido.
$cupomUrl = normalizarCodigoCupom((string) ($_GET['cupom'] ?? ''));

$tituloPagina = $turma['curso_nome'];
$telaPortal = 'turma';
require __DIR__ . '/../../includes/portal_header.php';
?>
<?php
$descricao = trim((string) ($turma['portal_descricao'] ?: $turma['curso_descricao']));
$agenda = textoAgendaTurma($turma);
// Preço em uma linha, para a barra fixa do celular.
$precoCurto = $mensalidade > 0 ? ($temPrazo ? $parcelas . 'x de ' . formatMoney($mensalidade) : formatMoney($valorAvista) . ' à vista') : 'Gratuito';
?>
<section class="curso-hero">
    <div>
        <a href="/portal/turmas.php" class="curso-voltar"><i class="bi bi-arrow-left"></i> Todos os cursos</a>
        <span class="rotulo-portal"><?= $restam > 0 ? 'Inscrições abertas' : 'Vagas esgotadas' ?></span>
        <h1 class="portal-titulo"><?= e($turma['curso_nome']) ?></h1>
        <div class="turma-nome"><?= e($turma['nome']) ?><?php if (!empty($turma['parceria'])): ?> · <?= e($turma['parceria']) ?><?php endif; ?></div>
        <dl class="curso-fatos">
            <div><dt>Início</dt><dd><?= $turma['data_inicio'] ? formatDate($turma['data_inicio']) : 'A definir' ?></dd></div>
            <div><dt>Duração</dt><dd><?= e(textoDuracaoTurma($turma)) ?></dd></div>
            <?php if ($agenda): ?><div><dt>Dias e horário</dt><dd><?= e($agenda) ?></dd></div><?php endif; ?>
            <?php if ($turma['local']): ?><div><dt>Local</dt><dd><?= e($turma['local']) ?></dd></div><?php endif; ?>
            <?php if ($turma['carga_horaria']): ?><div><dt>Carga horária</dt><dd><?= (int) $turma['carga_horaria'] ?> horas</dd></div><?php endif; ?>
            <?php if ($turma['professor_nome']): ?><div><dt>Professor(a)</dt><dd><?= e($turma['professor_nome']) ?></dd></div><?php endif; ?>
            <?php if ($turma['portal_inscricoes_ate']): ?><div><dt>Inscrições até</dt><dd><?= formatDate($turma['portal_inscricoes_ate']) ?></dd></div><?php endif; ?>
        </dl>
    </div>
    <?php if ($turma['portal_imagem']): ?>
        <div class="capa-turma curso-hero-capa">
            <img class="fundo" src="<?= e($turma['portal_imagem']) ?>" alt="">
            <img class="arte" src="<?= e($turma['portal_imagem']) ?>" alt="<?= e($turma['curso_nome']) ?>">
        </div>
    <?php else: ?>
        <div class="curso-hero-capa vazia"><i class="bi bi-mortarboard"></i></div>
    <?php endif; ?>
</section>

<div class="curso-corpo">
    <div>
        <?php if ($descricao): ?>
            <section class="curso-secao">
                <span class="rotulo-portal">Sobre o curso</span>
                <div class="curso-descricao"><?= e($descricao) ?></div>
            </section>
        <?php endif; ?>
        <?php if ($modulos): ?>
            <section class="curso-secao">
                <span class="rotulo-portal">Conteúdo</span>
                <h2>O que você vai aprender</h2>
                <ol class="curso-modulos">
                    <?php foreach ($modulos as $modulo): ?>
                        <li><span class="nome-modulo"><?= e($modulo['nome']) ?></span><?php if ($modulo['carga_horaria']): ?><span class="horas"><?= (int) $modulo['carga_horaria'] ?> h</span><?php else: ?><span></span><?php endif; ?></li>
                    <?php endforeach; ?>
                </ol>
            </section>
        <?php endif; ?>
    </div>

    <aside class="curso-compra" id="compra">
        <span class="rotulo-portal mb-2">Investimento</span>
        <?php if ($mensalidade > 0 && !$temPrazo): ?>
            <div class="preco-grande"><?= formatMoney($valorAvista) ?> <small>à vista</small></div>
        <?php elseif ($mensalidade > 0): ?>
            <div class="preco-grande"><small><?= $parcelas ?>x de</small><br><?= formatMoney($mensalidade) ?></div>
            <?php if ($parcelas > 1): ?><div class="preco-total">total do curso <?= formatMoney($valorTotal) ?></div><?php endif; ?>
            <?php if ($valorAvista !== null): ?><div class="preco-avista">ou <?= formatMoney($valorAvista) ?> à vista</div><?php endif; ?>
            <?php if ($turma['desconto_pontualidade_tipo'] !== 'nenhum' && (float) $turma['desconto_pontualidade_valor'] > 0 && $temPrazo): ?>
                <div class="linha-info boa"><i class="bi bi-alarm"></i> Pagando em dia: <?= $turma['desconto_pontualidade_tipo'] === 'valor' ? formatMoney($turma['desconto_pontualidade_valor']) : formatPercent($turma['desconto_pontualidade_valor']) ?> de desconto em cada mensalidade<?= (int) $turma['desconto_pontualidade_dias'] > 0 ? ' (até ' . (int) $turma['desconto_pontualidade_dias'] . ' dia' . ((int) $turma['desconto_pontualidade_dias'] === 1 ? '' : 's') . ' antes do vencimento)' : '' ?></div>
            <?php endif; ?>
            <?php if ($formaMensalidadeSecretaria): ?><div class="linha-info"><i class="bi bi-credit-card"></i> Mensalidades: <?= e(mb_strtolower($formaMensalidadeSecretaria)) ?>, pago na secretaria</div><?php endif; ?>
        <?php else: ?>
            <div class="preco-grande">Gratuito</div>
        <?php endif; ?>
        <?php if ($taxa > 0): ?><div class="linha-info">+ taxa de matrícula de <strong class="text-body"><?= formatMoney($taxa) ?></strong></div><?php endif; ?>
        <div class="mt-3"><span class="selo-vagas <?= $restam <= 5 ? 'poucas' : '' ?>"><?= $restam > 0 && $restam <= 5 ? '<i class="bi bi-fire"></i> ' : '' ?><?= e(textoVagasRestantes($restam)) ?></span></div>
        <div class="divisor"></div>

        <?php if ($minhaMatricula): ?>
            <div class="alert alert-<?= $minhaMatricula['status'] === 'pendente' ? 'warning' : 'success' ?> mb-2">
                <?= $minhaMatricula['status'] === 'pendente' ? 'Você já se inscreveu — falta o pagamento.' : 'Você já está matriculado nesta turma.' ?>
            </div>
            <a id="cta-principal" href="<?= $minhaMatricula['status'] === 'pendente' && $minhaMatricula['conta_receber_confirmacao_id'] ? '/portal/pagar.php?id=' . (int) $minhaMatricula['conta_receber_confirmacao_id'] : '/portal/meus_cursos.php' ?>" class="btn btn-brand btn-lg w-100"><?= $minhaMatricula['status'] === 'pendente' ? 'Ir para o pagamento' : 'Ver meus cursos' ?></a>
        <?php elseif (!$restam): ?>
            <button class="btn btn-secondary btn-lg w-100" disabled>Vagas esgotadas</button>
        <?php else: ?>
            <?php if (alunoLogado()): ?>
                <button type="button" id="cta-principal" class="btn btn-brand btn-lg w-100" data-bs-toggle="modal" data-bs-target="#modal-inscricao">Quero me inscrever <i class="bi bi-arrow-right"></i></button>
            <?php else: ?>
                <form method="post" action="/portal/inscrever.php">
                    <input type="hidden" name="turma_id" value="<?= (int) $turma['id'] ?>">
                    <input type="hidden" name="cupom" value="<?= e($cupomUrl) ?>">
                    <button type="submit" id="cta-principal" class="btn btn-brand btn-lg w-100">Garantir minha vaga <i class="bi bi-arrow-right"></i></button>
                </form>
            <?php endif; ?>
            <ul class="curso-garantias">
                <?php if ($pagaNaInscricao): ?>
                    <li><i class="bi <?= $confirmaNaSecretaria ? 'bi-building' : 'bi-qr-code' ?>"></i><span>Para confirmar a matrícula, pague <?= $taxa > 0 ? 'a taxa de matrícula' : 'a primeira mensalidade' ?> <?= $confirmaNaSecretaria ? '(' . e(mb_strtolower($confirmaNaSecretaria)) . ') na secretaria' : 'por Pix ou boleto em até ' . $prazoDias . ' dia(s)' ?>.</span></li>
                    <li><i class="bi bi-shield-check"></i><span><?= $turma['portal_modo_vaga'] === 'reserva'
                        ? ($confirmaNaSecretaria ? 'Sua vaga fica reservada até o pagamento.' : 'Sua vaga fica reservada durante esse prazo.')
                        : 'A vaga é garantida quando o pagamento é confirmado (por ordem de pagamento).' ?></span></li>
                <?php else: ?>
                    <li><i class="bi bi-shield-check"></i><span>Sua vaga é garantida na hora da inscrição.</span></li>
                <?php endif; ?>
                <?php if (!alunoLogado()): ?><li><i class="bi bi-person-check"></i><span>Você vai entrar ou criar sua conta antes de concluir.</span></li><?php endif; ?>
            </ul>
        <?php endif; ?>
    </aside>
</div>

<?php if ($restam > 0 || $minhaMatricula): ?>
    <div class="curso-barra" id="curso-barra">
        <div class="valor"><strong><?= e($precoCurto) ?></strong><span><?= e(textoVagasRestantes($restam)) ?></span></div>
        <button type="button" class="btn btn-brand" onclick="document.getElementById('cta-principal')?.click()"><?= $minhaMatricula ? ($minhaMatricula['status'] === 'pendente' ? 'Pagar' : 'Meus cursos') : 'Garantir vaga' ?></button>
    </div>
<?php endif; ?>
<?php if (alunoLogado() && !$minhaMatricula && $restam): ?>
<?php
    $primeiroVencimento = primeiroVencimentoPortal($turma, date('Y-m-d'));
    $prazoPagamento = date('d/m/Y', strtotime('+' . $prazoDias . ' days'));
?>
<div class="modal fade" id="modal-inscricao" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" action="/portal/inscrever.php" onsubmit="this.querySelector('[type=submit]').disabled = true; this.querySelector('[type=submit]').innerHTML = 'Inscrevendo...';">
            <input type="hidden" name="turma_id" value="<?= (int) $turma['id'] ?>">
            <input type="hidden" name="modalidade" id="modalidade" value="<?= $temPrazo ? 'prazo' : 'avista' ?>">
            <div class="modal-header">
                <h5 class="modal-title">Confirme sua inscrição</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="fw-semibold fs-5"><?= e($turma['curso_nome']) ?></div>
                <div class="text-muted mb-3"><?= e($turma['nome']) ?></div>
                <div class="small mb-3">
                    <div><i class="bi bi-calendar-event"></i> Início: <?= $turma['data_inicio'] ? formatDate($turma['data_inicio']) : 'a definir' ?></div>
                    <?php if ($agenda = textoAgendaTurma($turma)): ?><div><i class="bi bi-clock"></i> <?= e($agenda) ?></div><?php endif; ?>
                    <?php if ($turma['local']): ?><div><i class="bi bi-geo-alt"></i> <?= e($turma['local']) ?></div><?php endif; ?>
                </div>
                <?php if ($temPrazo && $valorAvista !== null): ?>
                <div class="mb-3">
                    <div class="small text-muted mb-1">Como você prefere pagar o curso?</div>
                    <div class="btn-group w-100" role="group">
                        <input type="radio" class="btn-check" name="escolha_modalidade" id="mod-prazo" value="prazo" checked>
                        <label class="btn btn-outline-secondary" for="mod-prazo"><?= $parcelas ?>x de <?= formatMoney($mensalidade) ?></label>
                        <input type="radio" class="btn-check" name="escolha_modalidade" id="mod-avista" value="avista">
                        <label class="btn btn-outline-secondary" for="mod-avista"><?= formatMoney($valorAvista) ?> à vista</label>
                    </div>
                </div>
                <?php endif; ?>
                <div class="border rounded p-3 mb-3">
                    <?php if ($taxa > 0): ?>
                        <div class="d-flex justify-content-between"><span>Matrícula <span class="text-muted small">(paga agora)</span></span><strong id="valor-taxa" data-original="<?= e(formatMoney($taxa)) ?>"><?= formatMoney($taxa) ?></strong></div>
                    <?php endif; ?>
                    <?php if ($mensalidade > 0): ?>
                        <?php $textoParcelas = $temPrazo ? '(' . $parcelas . 'x de ' . formatMoney($mensalidade) . ')' : '(à vista)'; ?>
                        <div class="d-flex justify-content-between mt-1"><span>Curso <span class="text-muted small" id="parcelas-curso" data-original="<?= e($textoParcelas) ?>"
                            data-prazo="<?= e('(' . $parcelas . 'x de ' . formatMoney($mensalidade) . ')') ?>" data-avista="(à vista)"><?= e($textoParcelas) ?></span></span><strong id="valor-curso" data-original="<?= e(formatMoney($valorTotal)) ?>"
                            data-prazo="<?= e(formatMoney($valorTotal)) ?>" data-avista="<?= e(formatMoney((float) $valorAvista)) ?>"><?= formatMoney($valorTotal) ?></strong></div>
                        <?php if (!$turma['data_inicio']): ?>
                            <div class="small text-muted"><i class="bi bi-hourglass-split"></i> Início a definir: agora você paga só a matrícula. As mensalidades são lançadas quando a turma tiver data de início.</div>
                        <?php else: ?>
                        <div class="small text-muted"><span id="texto-vencimento" data-prazo="1ª mensalidade em" data-avista="Pagamento do curso em"><?= $temPrazo ? '1ª mensalidade em' : 'Pagamento do curso em' ?></span> <?= formatDate($primeiroVencimento) ?><?= $formaMensalidadeSecretaria ? ' · ' . e(mb_strtolower($formaMensalidadeSecretaria)) . ', pago na secretaria' : '' ?></div>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($taxa <= 0 && $mensalidade <= 0): ?><div class="fw-semibold">Curso gratuito</div><?php endif; ?>
                </div>
                <?php if ($taxa > 0 || $mensalidade > 0): ?>
                <div class="mb-3">
                    <a href="#" class="small" id="cupom-abrir" <?= $cupomUrl ? 'style="display:none"' : '' ?>><i class="bi bi-ticket-perforated"></i> Tem um cupom de desconto?</a>
                    <div class="input-group input-group-sm" id="cupom-campo" <?= $cupomUrl ? '' : 'style="display:none"' ?>>
                        <input type="text" class="form-control text-uppercase" id="cupom-codigo" placeholder="Código do cupom" value="<?= e($cupomUrl) ?>" autocomplete="off">
                        <button class="btn btn-outline-secondary" type="button" id="cupom-aplicar">Aplicar</button>
                    </div>
                    <div class="small mt-1" id="cupom-mensagem"></div>
                    <input type="hidden" name="cupom" id="cupom-aplicado" value="">
                </div>
                <?php endif; ?>
                <?php if ($pagaNaInscricao): ?>
                    <div class="alert alert-info small mb-0">
                        <i class="bi bi-qr-code"></i>
                        Ao confirmar, você vai direto para o pagamento <?= $taxa > 0 ? 'da matrícula' : 'da 1ª mensalidade' ?> por <strong>Pix ou boleto</strong>.
                        Pague até <strong><?= $prazoPagamento ?></strong> —
                        <?= $turma['portal_modo_vaga'] === 'reserva' ? 'sua vaga fica reservada até lá.' : 'a vaga é garantida quando o pagamento for confirmado.' ?>
                    </div>
                <?php else: ?>
                    <div class="alert alert-success small mb-0"><i class="bi bi-check-circle"></i> Sua vaga é garantida na hora da inscrição.</div>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Voltar</button>
                <button type="submit" class="btn btn-brand"><?= $pagaNaInscricao ? 'Confirmar e ir para o pagamento' : 'Confirmar inscrição' ?></button>
            </div>
        </form>
    </div>
</div>
<script>
// Cupom: confere no servidor e mostra os valores com desconto. Só o
// cupom aplicado (campo escondido) vai junto da inscrição.
(() => {
    const campo = document.getElementById('cupom-codigo');
    if (!campo) return;
    const mensagem = document.getElementById('cupom-mensagem');
    const aplicado = document.getElementById('cupom-aplicado');
    // À vista / a prazo: troca os valores mostrados e reconfere o cupom.
    document.querySelectorAll('[name="escolha_modalidade"]').forEach((radio) => radio.addEventListener('change', () => {
        const modo = radio.value;
        document.getElementById('modalidade').value = modo;
        ['parcelas-curso', 'valor-curso', 'texto-vencimento'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) { el.dataset.original = el.dataset[modo]; el.textContent = el.dataset[modo]; }
        });
        if (aplicado.value || campo.value) aplicar();
    }));
    const restaurar = () => {
        aplicado.value = '';
        ['valor-taxa', 'parcelas-curso', 'valor-curso'].forEach((id) => { const el = document.getElementById(id); if (el) el.textContent = el.dataset.original; });
    };
    document.getElementById('cupom-abrir').addEventListener('click', (ev) => {
        ev.preventDefault();
        ev.target.closest('a').style.display = 'none';
        document.getElementById('cupom-campo').style.display = '';
        campo.focus();
    });
    campo.addEventListener('input', () => { campo.value = campo.value.toUpperCase().replace(/\s/g, ''); restaurar(); mensagem.textContent = ''; });
    campo.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') { ev.preventDefault(); aplicar(); } });
    document.getElementById('cupom-aplicar').addEventListener('click', aplicar);
    async function aplicar() {
        restaurar();
        if (!campo.value) return;
        mensagem.className = 'small mt-1 text-muted';
        mensagem.textContent = 'Conferindo...';
        try {
            const r = await (await fetch('/portal/cupom.php?turma_id=<?= (int) $turma['id'] ?>&modalidade=' + document.getElementById('modalidade').value + '&codigo=' + encodeURIComponent(campo.value))).json();
            mensagem.className = 'small mt-1 ' + (r.ok ? 'text-success fw-semibold' : 'text-danger');
            mensagem.textContent = r.mensagem;
            if (!r.ok) return;
            aplicado.value = r.codigo;
            const taxa = document.getElementById('valor-taxa');
            if (taxa) taxa.textContent = r.taxa_zero ? 'Grátis' : r.taxa;
            const parcelas = document.getElementById('parcelas-curso');
            if (parcelas) parcelas.textContent = '(' + r.parcelas + ')';
            const curso = document.getElementById('valor-curso');
            if (curso) curso.textContent = r.curso;
        } catch (e) {
            mensagem.className = 'small mt-1 text-danger';
            mensagem.textContent = 'Não foi possível conferir o cupom agora.';
        }
    }
    if (campo.value) document.getElementById('modal-inscricao').addEventListener('shown.bs.modal', aplicar, { once: true });
})();
</script>
<?php if (isset($_GET['inscrever'])): ?>
<script>
// Voltou do login / dos dados: abre a confirmação para não precisar clicar de novo.
document.addEventListener('DOMContentLoaded', () => bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-inscricao')).show());
</script>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/portal_footer.php'; ?>
