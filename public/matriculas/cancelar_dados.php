<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirLogin();

// O que o modal de cancelar/excluir matrícula precisa mostrar: situação,
// parcelas pagas e em aberto, boletos no banco e o CPF a digitar no termo.
exigirPermissaoAcao('cancelar_matricula', 'Seu perfil não pode cancelar nem excluir matrículas.');
$pdo = getDB();
$stmt = $pdo->prepare('SELECT m.id, m.status, a.nome, a.cpf, t.nome AS turma FROM matriculas m JOIN alunos a ON a.id = m.aluno_id JOIN turmas t ON t.id = m.turma_id WHERE m.id = ?');
$stmt->execute([(int) ($_GET['id'] ?? 0)]);
$m = $stmt->fetch();
if (!$m) {
    responderJson(['sucesso' => false, 'mensagem' => 'Matrícula não encontrada.']);
}

$stmt = $pdo->prepare(
    "SELECT cr.status, cr.valor, COALESCE(cr.valor_recebido, cr.valor) AS recebido,
            EXISTS (SELECT 1 FROM cobrancas_bancarias cb WHERE cb.conta_receber_id = cr.id AND cb.status = 'registrada') AS boleto
     FROM contas_receber cr WHERE cr.matricula_id = ? AND cr.excluido_em IS NULL AND cr.status IN ('pendente', 'pago')"
);
$stmt->execute([$m['id']]);
$pagas = ['qtd' => 0, 'total' => 0.0];
$abertas = [];
foreach ($stmt->fetchAll() as $p) {
    if ($p['status'] === 'pago') {
        $pagas['qtd']++;
        $pagas['total'] += (float) $p['recebido'];
    } else {
        $abertas[] = ['valor' => (float) $p['valor'], 'boleto' => (bool) $p['boleto']];
    }
}
$cpf = preg_replace('/\D/', '', (string) $m['cpf']);
if (strlen($cpf) !== 11) {
    responderJson(['sucesso' => false, 'mensagem' => 'O aluno está sem CPF no cadastro. Cadastre o CPF dele antes: é o que confirma o cancelamento.']);
}
// O termo mostra o CPF inteiro para quem vai digitar; fica registrado quem viu.
registrarAtividade('alunos', 'visualizacao', 'Viu o CPF completo de ' . $m['nome'] . ' (termo de cancelar/excluir matrícula)');

responderJson([
    'sucesso' => true,
    'aluno' => $m['nome'],
    'turma' => $m['turma'],
    'status' => $m['status'],
    // Com parcela paga, cancelar (as pagas ficam) só vale para matrícula ativa ou aguardando pagamento.
    'pode_cancelar' => in_array($m['status'], ['ativa', 'pendente'], true),
    'pagas' => $pagas,
    'abertas' => ['qtd' => count($abertas), 'total' => array_sum(array_column($abertas, 'valor')), 'boletos' => count(array_filter($abertas, fn ($p) => $p['boleto']))],
    'cpf' => cpfFormatado($cpf),
]);
