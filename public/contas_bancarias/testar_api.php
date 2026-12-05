<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/contas_bancarias/listar.php');
}

$pdo = getDB();
$id = (int) ($_POST['id'] ?? 0);

$stmt = $pdo->prepare('SELECT * FROM contas_bancarias WHERE id = ?');
$stmt->execute([$id]);
$conta = $stmt->fetch();
if (!$conta) {
    flash('danger', 'Conta bancária não encontrada.');
    redirect('/contas_bancarias/listar.php');
}

// Conferir permissões: testa cada API do banco com uma chamada que não
// registra nada e guarda o que está liberado ou barrado.
if (input('acao') === 'acessos') {
    $acessos = itauConferirAcessos($conta, contextoItau($pdo, $conta));
    if ($acessos['erro'] !== null) {
        flash('danger', 'Não deu para conferir: ' . $acessos['erro']);
        redirect('/contas_bancarias/form.php?id=' . $id . '&aba=api#acessos');
    }
    guardarAcessosConta($pdo, $id, $acessos['apis'], $acessos['escopos'], true);
    $barradas = array_keys(array_filter($acessos['apis'], fn ($a) => $a['liberado'] === false));
    $nomes = array_map(fn ($c) => itauApisConferidas()[$c][0] ?? $c, $barradas);
    registrarAtividade('configuracoes', 'verificacao', 'Permissões no banco (' . $conta['apelido'] . '): ' . ($nomes ? 'barradas — ' . implode(', ', $nomes) : 'tudo liberado'));
    flash($nomes ? 'warning' : 'success', $nomes ? 'O Itaú está barrando: ' . implode(', ', $nomes) . '.' : 'Tudo liberado no Itaú.');
    redirect('/contas_bancarias/form.php?id=' . $id . '&aba=api#acessos');
}

// Sempre pede um token novo: o objetivo é provar que as credenciais e o
// certificado funcionam agora, não que existe um token antigo no cache.
$resultado = obterTokenItau($pdo, $conta, true);

$stmt = $pdo->prepare('UPDATE contas_bancarias SET api_ultimo_teste_em = NOW(), api_ultimo_teste_ok = ?, api_ultimo_teste_mensagem = ? WHERE id = ?');
$stmt->execute([$resultado['ok'] ? 1 : 0, mb_strimwidth($resultado['mensagem'], 0, 255, '…', 'UTF-8'), $id]);

registrarAtividade('configuracoes', 'edicao', 'Teste da API do banco (' . $conta['apelido'] . '): ' . ($resultado['ok'] ? 'sucesso' : 'falha'));

flash($resultado['ok'] ? 'success' : 'danger', ($resultado['ok'] ? 'Conexão OK! ' : 'A conexão falhou. ') . $resultado['mensagem']);
redirect('/contas_bancarias/form.php?id=' . $id . '&aba=api');
