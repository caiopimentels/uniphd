<?php

// Liga a uma parcela um boleto que foi gerado direto no banco (app ou
// internet banking do Itaú) e não está no sistema. Consulta o boleto no
// banco pelo nosso número e grava na parcela, como se o sistema tivesse
// emitido: aviso de pagamento, conferência e baixa passam a funcionar.
//
//   php scripts/importar_boleto.php <nosso número>
//       mostra o boleto no banco e as parcelas que combinam (CPF do pagador)
//   php scripts/importar_boleto.php <nosso número> <nº da parcela>
//       liga o boleto àquela parcela (pede confirmação)
//   --conta=<id>   outra conta bancária (padrão: a conta com integração)
//   --sim          não pergunta (confirma direto)
//   --carteira=<n> carteira do boleto, se não for a da conta (ex.: 112)

require __DIR__ . '/../includes/bootstrap_cli.php';

$pdo = getDB();
$args = array_values(array_filter(array_slice($argv, 1), fn ($a) => !str_starts_with($a, '--')));
$opcoes = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(\w+)=(.*)$/', $a, $m)) {
        $opcoes[$m[1]] = $m[2];
    }
}
$sair = function (string $mensagem, int $codigo = 1) {
    fwrite($codigo ? STDERR : STDOUT, $mensagem . "\n");
    exit($codigo);
};

$nossoNumero = (int) preg_replace('/\D/', '', (string) ($args[0] ?? ''));
$parcelaId = (int) ($args[1] ?? 0);
if (!$nossoNumero) {
    $sair("Uso:\n  php scripts/importar_boleto.php <nosso número>              (consulta e sugere a parcela)\n  php scripts/importar_boleto.php <nosso número> <nº parcela>  (liga o boleto à parcela)");
}

$contas = contasConferenciaBoletos($pdo, isset($opcoes['conta']) ? (int) $opcoes['conta'] : null);
$conta = $contas[0] ?? null;
if (!$conta) {
    $sair('Nenhuma conta bancária ativa com integração' . (isset($opcoes['conta']) ? " com o id {$opcoes['conta']}" : '') . '.');
}
$numero = formatarNossoNumeroItau($nossoNumero);
// Boleto feito no app/internet banking pode estar em outra carteira (o
// "Nosso número" impresso vem como carteira/número-dígito, ex.: 112/00000567-8).
if (isset($opcoes['carteira'])) {
    $conta['itau_carteira'] = preg_replace('/\D/', '', $opcoes['carteira']);
}

$stmt = $pdo->prepare('SELECT cb.*, cr.descricao FROM cobrancas_bancarias cb JOIN contas_receber cr ON cr.id = cb.conta_receber_id WHERE cb.conta_bancaria_id = ? AND cb.nosso_numero = ?');
$stmt->execute([$conta['id'], $nossoNumero]);
if ($existente = $stmt->fetch()) {
    $sair("O boleto nº {$numero} já está no sistema: parcela #{$existente['conta_receber_id']} ({$existente['descricao']}), situação \"{$existente['status']}\".");
}

echo "Consultando o boleto nº {$numero} no banco ({$conta['apelido']})...\n";
$consulta = consultarBoletoItau($pdo, $conta, $nossoNumero, $parcelaId ?: null);
if (!$consulta['ok'] || !$consulta['boleto']) {
    $sair('Não deu para consultar: ' . ($consulta['mensagem'] ?: 'o banco não encontrou este boleto.')
        . ($consulta['ok'] ? "\nProcurei na carteira {$conta['itau_carteira']}. Confira no boleto o campo \"Nosso número\" (vem como carteira/número-dígito, ex.: 112/00000567-8) e rode com a carteira certa:\n  php scripts/importar_boleto.php {$numero} --carteira=112" : ''));
}
$b = itauLerBoletoConsultado($consulta['boleto']);
echo "\nNo banco:\n"
    . "  Pagador:    {$b['pagador_nome']} · CPF/CNPJ " . cpfMascarado($b['pagador_documento']) . "\n"
    . '  Valor:      ' . formatMoney($b['valor']) . "\n"
    . '  Vencimento: ' . formatDate($b['vencimento']) . ($b['emissao'] ? ' · emitido em ' . formatDate($b['emissao']) : '') . "\n"
    . "  Situação:   {$b['situacao']}\n"
    . '  Pix no boleto: ' . ($b['pix'] ? 'sim' : 'não') . "\n";

// Parcelas que podem ser deste boleto: em aberto, sem boleto ativo, do aluno com o CPF do pagador.
$livre = "cr.status = 'pendente' AND cr.excluido_em IS NULL
    AND NOT EXISTS (SELECT 1 FROM cobrancas_bancarias x WHERE x.conta_receber_id = cr.id AND x.status IN ('pendente_envio', 'registrada', 'paga'))";

if (!$parcelaId) {
    $stmt = $pdo->prepare(
        "SELECT cr.id, cr.descricao, cr.valor, cr.data_vencimento FROM contas_receber cr JOIN alunos a ON a.id = cr.aluno_id
         WHERE {$livre} AND REPLACE(REPLACE(a.cpf, '.', ''), '-', '') = ?
         ORDER BY (cr.valor = ?) + (cr.data_vencimento = ?) DESC, cr.data_vencimento"
    );
    $stmt->execute([$b['pagador_documento'], $b['valor'], $b['vencimento']]);
    $candidatas = $stmt->fetchAll();
    if (!$candidatas) {
        $sair("\nNenhuma parcela em aberto (e sem boleto) de aluno com o CPF do pagador. Ache a parcela no sistema e rode:\n  php scripts/importar_boleto.php {$numero} <nº da parcela>");
    }
    echo "\nParcelas em aberto deste pagador (a primeira é a que mais combina):\n";
    foreach ($candidatas as $c) {
        $igual = ((float) $c['valor'] === $b['valor'] ? ' valor igual' : '') . ($c['data_vencimento'] === $b['vencimento'] ? ' · vencimento igual' : '');
        echo "  #{$c['id']}  {$c['descricao']} · " . formatMoney($c['valor']) . ' · vence ' . formatDate($c['data_vencimento']) . ($igual ? "  ← {$igual}" : '') . "\n";
    }
    $sair("\nPara ligar o boleto, rode com o nº da parcela:\n  php scripts/importar_boleto.php {$numero} {$candidatas[0]['id']}", 0);
}

$stmt = $pdo->prepare("SELECT cr.*, a.nome AS aluno_nome, a.cpf AS aluno_cpf FROM contas_receber cr LEFT JOIN alunos a ON a.id = cr.aluno_id WHERE cr.id = ? AND {$livre}");
$stmt->execute([$parcelaId]);
$parcela = $stmt->fetch();
if (!$parcela) {
    $sair("A parcela #{$parcelaId} não existe, não está em aberto ou já tem boleto no sistema.");
}
echo "\nParcela #{$parcelaId}: {$parcela['descricao']} · {$parcela['aluno_nome']} · " . formatMoney($parcela['valor']) . ' · vence ' . formatDate($parcela['data_vencimento']) . "\n";
$avisos = [];
if (preg_replace('/\D/', '', (string) $parcela['aluno_cpf']) !== $b['pagador_documento']) {
    $avisos[] = 'o CPF do aluno da parcela NÃO é o do pagador do boleto';
}
if (round((float) $parcela['valor'], 2) !== $b['valor']) {
    $avisos[] = 'o valor é diferente (vale o do boleto no banco para o pagamento)';
}
if ($parcela['data_vencimento'] !== $b['vencimento']) {
    $avisos[] = 'o vencimento é diferente';
}
foreach ($avisos as $aviso) {
    echo "  ATENÇÃO: {$aviso}\n";
}
if (!isset($opcoes['sim'])) {
    echo "\nLigar o boleto nº {$numero} a esta parcela? (s/n) ";
    if (strtolower(trim((string) fgets(STDIN))) !== 's') {
        $sair('Nada foi feito.', 0);
    }
}

$pdo->beginTransaction();
try {
    $pdo->prepare('SELECT id FROM contas_receber WHERE id = ? FOR UPDATE')->execute([$parcelaId]);
    $pdo->prepare(
        "INSERT INTO cobrancas_bancarias (conta_receber_id, conta_bancaria_id, instrumento, nosso_numero, valor, data_vencimento, status,
                                          linha_digitavel, codigo_barras, pix_copia_cola, txid, resposta)
         VALUES (?, ?, ?, ?, ?, ?, 'registrada', ?, ?, ?, ?, ?)"
    )->execute([
        $parcelaId, $conta['id'], $b['instrumento'], $nossoNumero, $b['valor'], $b['vencimento'],
        $b['linha_digitavel'], $b['codigo_barras'], $b['pix'], $b['txid'],
        json_encode(['origem' => 'gerado no banco e ligado pelo importar_boleto', 'consulta' => $consulta['boleto']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $cobrancaId = (int) $pdo->lastInsertId();
    // O número veio de fora do sistema: a sequência da conta pula para depois
    // dele, senão um boleto novo do sistema tentaria repetir o número.
    $pdo->prepare('UPDATE contas_bancarias SET proximo_nosso_numero = GREATEST(proximo_nosso_numero, ?) WHERE id = ?')->execute([$nossoNumero + 1, $conta['id']]);
    registrarHistoricoParcela($pdo, $parcelaId, 'boleto_ligado', "Boleto nº {$numero} gerado direto no banco ligado à parcela ("
        . formatMoney($b['valor']) . ', vence ' . formatDate($b['vencimento']) . ').');
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    $sair('Não deu para gravar: ' . $e->getMessage());
}
registrarAtividadeSistema('contas_receber', 'edicao', "Boleto nº {$numero} (gerado no banco) ligado à parcela #{$parcelaId}: {$parcela['descricao']}");

// Se o banco já mostra pago ou baixado, resolve agora (como a conferência de boletos).
$stmt = $pdo->prepare('SELECT cb.*, cr.status AS parcela_status FROM cobrancas_bancarias cb JOIN contas_receber cr ON cr.id = cb.conta_receber_id WHERE cb.id = ?');
$stmt->execute([$cobrancaId]);
$r = conferirCobrancaItau($pdo, $conta, $stmt->fetch(), 'Itaú (boleto ligado à parcela)');
echo "\nPronto: boleto nº {$numero} ligado à parcela #{$parcelaId}. No banco: {$r['mensagem']}\n";
