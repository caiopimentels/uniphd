<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirAdmin();

$pdo = getDB();
$contas = $pdo->query(
    "SELECT cb.*,
            (SELECT GROUP_CONCAT(fp.nome ORDER BY fp.nome SEPARATOR ', ') FROM formas_pagamento fp WHERE fp.conta_bancaria_id = cb.id) AS formas
     FROM contas_bancarias cb
     ORDER BY cb.ativo DESC, cb.padrao DESC, cb.apelido"
)->fetchAll();
$integracoes = integracoesBancariasDisponiveis();

// Conferir boletos: todas as contas com integração de uma vez (ou uma só,
// pelo filtro). As consultas vão por conferir_boletos.php.
$contasConferencia = contasConferenciaBoletos($pdo);
$filtro = filtroConferenciaBoletos($_GET);
if ($filtro['conta'] && !in_array($filtro['conta'], array_map('intval', array_column($contasConferencia, 'id')), true)) {
    $filtro['conta'] = 0;
}
$abertosPorConta = $contasConferencia ? boletosAbertosConferencia($pdo, $filtro, true) : [];
$totalAbertos = array_sum(array_column($abertosPorConta, 'qtd'));
$ontem = date('Y-m-d', strtotime('-1 day'));
$atalhos = [
    'Vencidos' => ['', $ontem],
    'Vencidos este mês' => [date('Y-m-01'), $ontem],
    'A vencer' => [date('Y-m-d'), ''],
    'Todos' => ['', ''],
];
$agendadas = array_values(array_filter($contasConferencia, fn ($c) => $c['conferencia_horario'] !== null));
$agendada = (bool) $agendadas;
$horarioAgendado = substr((string) ($agendadas[0]['conferencia_horario'] ?? '07:00'), 0, 5);
$periodoAgendado = ($agendadas[0]['conferencia_periodo'] ?? 'vencidos') === 'todos' ? 'todos' : 'vencidos';

$pageTitle = 'Configurações';
$pageBreadcrumb = 'Administração';
$activeMenu = 'configuracoes';
$pageAction = '<a href="/contas_bancarias/form.php" class="btn btn-brand"><i class="bi bi-plus-lg"></i> Incluir conta</a>';
require __DIR__ . '/../../includes/layout_header.php';
$abaAtiva = 'contas';
require __DIR__ . '/../../includes/abas_configuracoes.php';
?>

<p class="text-muted">
    Contas onde a instituição recebe. Uma conta com <strong>integração</strong> gera boleto/Pix direto no banco;
    as formas de pagamento (Boleto, Pix...) são ligadas a ela em <a href="/formas_pagamento/listar.php">Formas de pagamento</a>.
</p>
<?php if ($integracoes): ?>
    <p class="small text-muted">
        <i class="bi bi-plug"></i> Bancos com integração:
        <?php foreach ($integracoes as $banco): ?>
            <span class="badge <?= $banco['no_sistema'] ? 'text-bg-warning' : 'text-bg-light border text-muted' ?>" title="<?= $banco['no_sistema'] ? '' : 'Já está na integração bancária; falta ligar neste sistema' ?>"><?= e($banco['nome_curto']) ?><?= $banco['no_sistema'] ? '' : ' (em breve)' ?></span>
        <?php endforeach; ?>
    </p>
<?php endif; ?>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover mb-0 align-middle">
            <thead><tr><th>Conta</th><th>Banco</th><th>Agência / conta</th><th>Integração</th><th>Formas vinculadas</th><th class="text-end">Próx. nosso nº</th><th>Situação</th><th class="text-end">Ações</th></tr></thead>
            <tbody>
            <?php if (!$contas): ?>
                <tr><td colspan="8" class="text-center text-muted py-4">Nenhuma conta bancária cadastrada.</td></tr>
            <?php endif; ?>
            <?php foreach ($contas as $c): ?>
                <tr class="cursor-pointer" onclick="window.location='/contas_bancarias/form.php?id=<?= (int) $c['id'] ?>'">
                    <td>
                        <?= e($c['apelido']) ?>
                        <?php if ($c['padrao']): ?><span class="badge text-bg-info">Padrão</span><?php endif; ?>
                    </td>
                    <td><?= e($c['banco_codigo']) ?> · <?= e($c['banco_nome']) ?></td>
                    <td><?= e($c['agencia']) ?> / <?= e($c['conta']) ?><?= $c['conta_digito'] !== null && $c['conta_digito'] !== '' ? '-' . e($c['conta_digito']) : '' ?></td>
                    <td>
                        <?php if ($nomeIntegracao = nomeIntegracaoConta($c['integracao'])): ?>
                            <span class="badge text-bg-warning"><i class="bi bi-plug"></i> <?= e($nomeIntegracao) ?></span>
                        <?php else: ?>
                            <span class="text-muted small">Sem integração</span>
                        <?php endif; ?>
                    </td>
                    <td class="small"><?= e($c['formas'] ?: '-') ?></td>
                    <td class="text-end"><?= $c['integracao'] === 'itau' && function_exists('formatarNossoNumeroItau') ? e(formatarNossoNumeroItau((int) $c['proximo_nosso_numero'])) : '-' ?></td>
                    <td><?= $c['ativo'] ? '<span class="badge text-bg-success">Ativa</span>' : '<span class="badge text-bg-secondary">Inativa</span>' ?></td>
                    <td class="text-end" onclick="event.stopPropagation();">
                        <form action="/contas_bancarias/excluir.php" method="post" class="d-inline" onsubmit="return confirm('Ativar/desativar esta conta?');">
                            <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-secondary" title="Ativar/desativar"><i class="bi <?= $c['ativo'] ? 'bi-toggle-on' : 'bi-toggle-off' ?>"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($contasConferencia && !problemaIntegracaoBancaria()): ?>
<div class="secao mt-4" id="conferir-boletos">
    <div class="secao-titulo"><i class="bi bi-arrow-repeat"></i> Conferir boletos</div>
    <p class="small text-muted">Pergunta ao banco a situação dos boletos que ainda não estão pagos no sistema, de todas as contas com integração. O que estiver pago é baixado na hora, como no aviso automático.</p>

    <form method="get" action="/contas_bancarias/listar.php#conferir-boletos" class="card mb-3"><div class="card-body d-flex flex-wrap align-items-end gap-2">
        <?php if (count($contasConferencia) > 1): ?>
            <div><label class="form-label small mb-1">Conta</label>
                <select name="conta" class="form-select form-select-sm">
                    <option value="0">Todas as contas</option>
                    <?php foreach ($contasConferencia as $c): ?>
                        <option value="<?= (int) $c['id'] ?>" <?= $filtro['conta'] === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['apelido']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <div><label class="form-label small mb-1">Vencimento de</label><input type="date" name="de" class="form-control form-control-sm" value="<?= e($filtro['de']) ?>"></div>
        <div><label class="form-label small mb-1">até</label><input type="date" name="ate" class="form-control form-control-sm" value="<?= e($filtro['ate']) ?>"></div>
        <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-funnel"></i> Filtrar</button>
        <div class="d-flex flex-wrap gap-1 ms-md-2">
            <?php foreach ($atalhos as $rotulo => [$aDe, $aAte]): ?>
                <a class="btn btn-sm <?= $aDe === $filtro['de'] && $aAte === $filtro['ate'] ? 'btn-brand' : 'btn-light border' ?>" href="?<?= e(http_build_query(array_filter(['conta' => $filtro['conta'] ?: null]) + ['de' => $aDe, 'ate' => $aAte])) ?>#conferir-boletos"><?= e($rotulo) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="small text-muted w-100">Deixe uma data em branco para não limitar daquele lado.</div>
    </div></form>

    <div class="card mb-3"><div class="card-body">
        <div class="fw-semibold mb-2">
            Boletos ainda não pagos no sistema, <?= $filtro['de'] === '' && $filtro['ate'] === '' ? 'todos os vencimentos' : ($filtro['de'] === '' ? 'vencimento até ' . formatDate($filtro['ate']) : ($filtro['ate'] === '' ? 'vencimento a partir de ' . formatDate($filtro['de']) : 'vencimento de ' . formatDate($filtro['de']) . ' a ' . formatDate($filtro['ate']))) ?>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-3">
            <table class="table table-sm mb-0 flex-grow-1" style="max-width: 560px;">
                <?php foreach ($contasConferencia as $c): if ($filtro['conta'] && $filtro['conta'] !== (int) $c['id']) continue; $a = $abertosPorConta[$c['id']] ?? ['qtd' => 0, 'total' => 0]; ?>
                    <tr><td><?= e($c['apelido']) ?><?php if (nomeIntegracaoConta($c['integracao']) !== $c['apelido']): ?> <span class="small text-muted">· <?= e(nomeIntegracaoConta($c['integracao'])) ?></span><?php endif; ?></td><td class="text-end"><?= (int) $a['qtd'] ?> boleto(s)</td><td class="text-end"><?= formatMoney($a['total']) ?></td></tr>
                <?php endforeach; ?>
            </table>
            <button type="button" class="btn btn-brand ms-auto" id="btn-conferir" onclick="conferirBoletos()" <?= $totalAbertos ? '' : 'disabled' ?>>
                <i class="bi bi-arrow-repeat"></i> Conferir agora<?= !$filtro['conta'] && count($contasConferencia) > 1 ? ' (todas as contas)' : '' ?>
            </button>
        </div>
    </div></div>

    <div id="conferir-painel" class="card mb-3 d-none"><div class="card-body">
        <div id="conferir-status" class="mb-2 small text-muted">Buscando boletos...</div>
        <div class="progress mb-3" style="height: 8px"><div class="progress-bar" id="conferir-barra" style="width: 0%"></div></div>
        <div class="d-flex flex-wrap gap-2 mb-3 small" id="conferir-resumo"></div>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0"><tbody id="conferir-lista"></tbody></table></div>
    </div></div>

    <form method="post" action="/contas_bancarias/conferir_boletos.php" class="card mb-3" id="ultima-conferencia"><div class="card-body">
        <input type="hidden" name="acao" value="agendar">
        <div class="d-flex flex-wrap align-items-end gap-3">
            <div class="form-check form-switch mb-1">
                <input class="form-check-input" type="checkbox" role="switch" id="conferencia-ligada" name="conferencia_ligada" value="1" <?= $agendada ? 'checked' : '' ?> onchange="document.getElementById('conferencia-campos').classList.toggle('d-none', !this.checked)">
                <label class="form-check-label fw-semibold" for="conferencia-ligada">Conferir automaticamente todos os dias</label>
            </div>
            <div id="conferencia-campos" class="d-flex flex-wrap align-items-end gap-2 <?= $agendada ? '' : 'd-none' ?>">
                <div><label class="form-label small mb-1">Horário</label><input type="time" name="conferencia_horario" class="form-control form-control-sm" value="<?= e($horarioAgendado) ?>"></div>
                <div><label class="form-label small mb-1">Quais boletos</label>
                    <select name="conferencia_periodo" class="form-select form-select-sm">
                        <option value="vencidos" <?= $periodoAgendado !== 'todos' ? 'selected' : '' ?>>Só os vencidos</option>
                        <option value="todos" <?= $periodoAgendado === 'todos' ? 'selected' : '' ?>>Todos em aberto (inclui a vencer)</option>
                    </select>
                </div>
                <?php if (count($contasConferencia) > 1): ?>
                    <div><div class="form-label small mb-1">Contas</div>
                        <div class="d-flex flex-wrap gap-3">
                            <?php foreach ($contasConferencia as $c): ?>
                                <label class="form-check small mb-1"><input type="checkbox" class="form-check-input" name="conferencia_contas[]" value="<?= (int) $c['id'] ?>" <?= !$agendada || $c['conferencia_horario'] !== null ? 'checked' : '' ?>> <?= e($c['apelido']) ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php else: ?>
                    <input type="hidden" name="conferencia_contas[]" value="<?= (int) $contasConferencia[0]['id'] ?>">
                <?php endif; ?>
            </div>
            <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-check-lg"></i> Salvar</button>
        </div>
        <div class="small text-muted mt-2">Faz sozinho o mesmo que o "Conferir agora", uma vez por dia no horário escolhido, uma conta depois da outra. O sino só avisa se der erro.</div>
        <?php
        $estiloItem = [
            'baixado' => ['bi-check-circle-fill text-success', 'Estava pago — baixado'],
            'baixado_banco' => ['bi-slash-circle text-secondary', 'Baixado no banco sem pagamento'],
            'atencao' => ['bi-exclamation-triangle-fill text-warning', 'Não encontrado no banco'],
            'erro' => ['bi-x-circle-fill text-danger', 'Erro na consulta'],
        ];
        ?>
        <?php foreach ($contasConferencia as $c): if (!$c['conferencia_ultima_em']) continue; $itensUltima = json_decode((string) ($c['conferencia_ultima_itens'] ?? ''), true) ?: []; ?>
            <div class="mt-3 small">
                <strong><?= e($c['apelido']) ?></strong> — última conferência automática: <?= formatDateTime($c['conferencia_ultima_em']) ?><?= $c['conferencia_ultima_resumo'] ? ' — ' . e($c['conferencia_ultima_resumo']) : '' ?>
            </div>
            <?php if ($itensUltima): ?>
                <div class="table-responsive mt-1"><table class="table table-sm align-middle mb-0">
                    <?php foreach ($itensUltima as $it): [$icone, $rotulo] = $estiloItem[$it['resultado']] ?? $estiloItem['erro']; ?>
                        <tr>
                            <td style="width: 28px"><i class="bi <?= $icone ?>"></i></td>
                            <td><a href="#" onclick="abrirParcela(<?= (int) $it['parcela'] ?>, 'historico'); return false" class="fw-semibold" title="Ver a parcela e o histórico"><?= e($it['quem']) ?></a><div class="small text-muted"><?= e($it['descricao']) ?> · nº <?= e($it['nosso_numero']) ?></div></td>
                            <td class="small text-nowrap"><?= formatDate($it['vencimento']) ?><br><?= formatMoney($it['valor']) ?></td>
                            <td class="small"><div class="fw-semibold"><?= e($rotulo) ?></div><div class="text-muted"><?= e($it['mensagem']) ?></div></td>
                        </tr>
                    <?php endforeach; ?>
                </table></div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div></form>
</div>
<script>const URL_CONFERIR = <?= json_encode('/contas_bancarias/conferir_boletos.php?' . http_build_query(['conta' => $filtro['conta'], 'de' => $filtro['de'], 'ate' => $filtro['ate']])) ?>;
const VARIAS_CONTAS = <?= !$filtro['conta'] && count($contasConferencia) > 1 ? 'true' : 'false' ?>;</script>
<script>
let conferindo = false;
async function conferirBoletos() {
    const lista = document.getElementById('conferir-lista');
    const status = document.getElementById('conferir-status');
    const barra = document.getElementById('conferir-barra');
    const resumo = document.getElementById('conferir-resumo');
    lista.innerHTML = '';
    resumo.innerHTML = '';
    barra.style.width = '0%';
    barra.className = 'progress-bar progress-bar-striped progress-bar-animated';
    status.textContent = 'Buscando boletos...';
    document.getElementById('conferir-painel').classList.remove('d-none');
    document.getElementById('btn-conferir').disabled = true;
    let boletos;
    try {
        boletos = (await (await fetch(URL_CONFERIR + '&lista=1')).json()).boletos;
    } catch (e) {
        status.innerHTML = '<span class="text-danger">Não foi possível buscar os boletos.</span>';
        document.getElementById('btn-conferir').disabled = false;
        return;
    }
    if (!boletos.length) {
        status.textContent = 'Nenhum boleto em aberto neste período.';
        barra.className = 'progress-bar bg-success';
        barra.style.width = '100%';
        document.getElementById('btn-conferir').disabled = false;
        return;
    }
    const cont = { aberto: 0, baixado: 0, baixado_banco: 0, atencao: 0, erro: 0 };
    const estilo = {
        aberto: ['bi-hourglass-split text-muted', 'Em aberto no banco'],
        baixado: ['bi-check-circle-fill text-success', 'Estava pago — baixado agora'],
        baixado_banco: ['bi-slash-circle text-secondary', 'Baixado no banco sem pagamento'],
        atencao: ['bi-exclamation-triangle-fill text-warning', 'Não encontrado no banco'],
        erro: ['bi-x-circle-fill text-danger', 'Erro na consulta'],
        ok: ['bi-check2 text-muted', 'Já resolvido'],
    };
    const pintarResumo = () => {
        resumo.innerHTML = `<span class="badge text-bg-light border">${cont.aberto} em aberto</span>`
            + `<span class="badge text-bg-success">${cont.baixado} baixado(s) agora</span>`
            + (cont.baixado_banco ? `<span class="badge text-bg-secondary">${cont.baixado_banco} baixado(s) no banco sem pagamento</span>` : '')
            + (cont.atencao ? `<span class="badge text-bg-warning">${cont.atencao} não encontrado(s)</span>` : '')
            + (cont.erro ? `<span class="badge text-bg-danger">${cont.erro} com erro</span>` : '');
    };
    conferindo = true;
    for (let i = 0; i < boletos.length && conferindo; i++) {
        const b = boletos[i];
        if (i > 0) await new Promise(ok => setTimeout(ok, 1000)); // 1 consulta por segundo ao banco
        status.textContent = `Conferindo ${i + 1} de ${boletos.length}...`;
        const tr = document.createElement('tr');
        tr.innerHTML = `<td style="width: 28px"><span class="spinner-border spinner-border-sm text-muted"></span></td>`
            + `<td><div class="fw-semibold">${escapeHtml(b.quem)}</div><div class="small text-muted">${escapeHtml(b.descricao)} · nº ${escapeHtml(b.nosso_numero)}${VARIAS_CONTAS ? ' · ' + escapeHtml(b.conta) : ''}</div></td>`
            + `<td class="small text-nowrap">${escapeHtml(b.vencimento)}<br>${escapeHtml(b.valor)}</td><td class="small resultado"></td>`;
        lista.prepend(tr);
        let r;
        try {
            const corpo = new FormData();
            corpo.append('cobranca', b.id);
            r = await (await fetch(URL_CONFERIR, { method: 'POST', body: corpo })).json();
        } catch (e) {
            r = { resultado: 'erro', mensagem: 'Falha de conexão.' };
        }
        const [icone, rotulo] = estilo[r.resultado] || estilo.erro;
        tr.cells[0].innerHTML = `<i class="bi ${icone}"></i>`;
        tr.querySelector('.resultado').innerHTML = `<div class="fw-semibold">${rotulo}</div><div class="text-muted">${escapeHtml(r.mensagem || '')}</div>`;
        if (r.resultado === 'aberto' || r.resultado === 'ok') {
            cont.aberto++;
            tr.classList.add('opacity-75');
        } else {
            cont[r.resultado in cont ? r.resultado : 'erro']++;
        }
        barra.style.width = ((i + 1) / boletos.length * 100) + '%';
        pintarResumo();
    }
    barra.className = 'progress-bar ' + (cont.erro ? 'bg-warning' : 'bg-success');
    status.textContent = conferindo ? `Pronto: ${boletos.length} boleto(s) conferido(s).` + (cont.baixado ? ' As parcelas pagas já estão baixadas em Contas a receber.' : '') + (cont.erro ? ` ${cont.erro} não puderam ser conferido(s) — tente de novo mais tarde.` : (cont.baixado ? '' : ' Nenhum pagamento perdido.')) : 'Conferência interrompida.';
    conferindo = false;
    document.getElementById('btn-conferir').disabled = false;
}
</script>
<?php $voltarParcela = 'lista'; require __DIR__ . '/../../includes/modal_parcela.php'; ?>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>
