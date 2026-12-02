<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirAdmin();

// Conferir boletos (a tela fica em Contas bancárias, para todas as contas
// de uma vez): confere no banco, um a um, os boletos de parcelas ainda
// pendentes. Se o banco mostrar pagamento, a parcela é baixada como no
// aviso do webhook.
//   GET               → volta para a tela (Contas bancárias)
//   GET lista=1       → boletos a conferir (JSON); conta, de, ate = filtro
//   POST cobranca     → consulta um boleto e baixa se estiver pago (JSON)
//   POST acao=agendar → conferência automática: horário, quais boletos e contas
$pdo = getDB();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && empty($_GET['lista'])) {
    // Endereço antigo (aba dentro da conta, links do sino): mesma tela, já filtrada.
    $conta = (int) ($_GET['id'] ?? $_GET['conta'] ?? 0);
    redirect('/contas_bancarias/listar.php' . ($conta ? '?conta=' . $conta : '') . '#conferir-boletos');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $contas = array_column(contasConferenciaBoletos($pdo), 'apelido', 'id');
    responderJson(['boletos' => array_map(fn ($l) => [
        'id' => (int) $l['id'],
        'conta' => $contas[$l['conta_bancaria_id']] ?? '',
        'nosso_numero' => formatarNossoNumeroItau((int) $l['nosso_numero']),
        'quem' => $l['aluno'] ?: $l['descricao'],
        'descricao' => $l['descricao'],
        'vencimento' => formatDate($l['data_vencimento']),
        'valor' => formatMoney($l['valor']),
    ], boletosAbertosConferencia($pdo, filtroConferenciaBoletos($_GET)))]);
}

// Conferência automática: um horário e um tipo para todas as contas, e
// quais contas entram (as desmarcadas ficam sem horário = desligadas).
if (($_POST['acao'] ?? '') === 'agendar') {
    $voltar = '/contas_bancarias/listar.php#ultima-conferencia';
    $horario = trim((string) ($_POST['conferencia_horario'] ?? ''));
    $ligada = !empty($_POST['conferencia_ligada']);
    $marcadas = array_map('intval', (array) ($_POST['conferencia_contas'] ?? []));
    if ($ligada && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $horario)) {
        flash('warning', 'Escolha o horário da conferência automática.');
        redirect($voltar);
    }
    if ($ligada && !$marcadas) {
        flash('warning', 'Marque as contas que entram na conferência automática.');
        redirect($voltar);
    }
    $periodo = ($_POST['conferencia_periodo'] ?? '') === 'todos' ? 'todos' : 'vencidos';
    $nomes = [];
    foreach (contasConferenciaBoletos($pdo) as $conta) {
        $entra = $ligada && in_array((int) $conta['id'], $marcadas, true);
        $pdo->prepare('UPDATE contas_bancarias SET conferencia_horario = ?, conferencia_periodo = ? WHERE id = ?')
            ->execute([$entra ? $horario . ':00' : null, $periodo, $conta['id']]);
        if ($entra) {
            $nomes[] = $conta['apelido'];
        }
    }
    registrarAtividade('configuracoes', 'edicao', 'Conferência automática de boletos: '
        . ($ligada ? "todos os dias às {$horario}, " . ($periodo === 'todos' ? 'todos em aberto' : 'só vencidos') . ' — ' . implode(', ', $nomes) : 'desligada'));
    flash('success', $ligada ? "Conferência automática ligada: todos os dias às {$horario}." : 'Conferência automática desligada.');
    redirect($voltar);
}

$stmt = $pdo->prepare(
    "SELECT cb.*, cr.status AS parcela_status FROM cobrancas_bancarias cb JOIN contas_receber cr ON cr.id = cb.conta_receber_id WHERE cb.id = ?"
);
$stmt->execute([(int) ($_POST['cobranca'] ?? 0)]);
$cobranca = $stmt->fetch();
$conta = $cobranca ? (contasConferenciaBoletos($pdo, (int) $cobranca['conta_bancaria_id'])[0] ?? null) : null;
if (!$cobranca || !$conta) {
    responderJson(['resultado' => 'erro', 'mensagem' => 'Boleto não encontrado.']);
}
$r = conferirCobrancaItau($pdo, $conta, $cobranca, 'Itaú (conferência manual)');
if ($r['resultado'] === 'baixado') {
    registrarAtividade('contas_receber', 'baixa', 'Conferência de boletos no Itaú: nosso nº ' . formatarNossoNumeroItau((int) $cobranca['nosso_numero']) . ' estava pago — ' . $r['mensagem']);
} elseif ($r['resultado'] === 'baixado_banco') {
    registrarAtividade('contas_receber', 'edicao', 'Conferência de boletos no Itaú: nosso nº ' . formatarNossoNumeroItau((int) $cobranca['nosso_numero']) . ' — ' . $r['mensagem']);
}
responderJson($r);
