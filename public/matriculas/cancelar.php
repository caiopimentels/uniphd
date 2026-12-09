<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirLogin();
exigirPermissaoAcao('cancelar_matricula', 'Seu perfil não pode cancelar matrículas.');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/turmas/listar.php');
}

$pdo = getDB();
$id = (int) ($_POST['id'] ?? 0);
$dataCancelamento = date('Y-m-d');

$stmt = $pdo->prepare(
    'SELECT m.*, a.nome AS aluno_nome, a.cpf AS aluno_cpf, t.nome AS turma_nome
     FROM matriculas m JOIN alunos a ON a.id = m.aluno_id JOIN turmas t ON t.id = m.turma_id
     WHERE m.id = ?'
);
$stmt->execute([$id]);
$matricula = $stmt->fetch();

if (!$matricula || !in_array($matricula['status'], ['ativa', 'pendente'], true)) {
    flash('danger', 'Só matrículas ativas ou aguardando pagamento podem ser canceladas.');
    redirect($matricula ? '/matriculas/visualizar.php?id=' . $id : '/turmas/listar.php');
}

$voltarErro = input('voltar') === 'turma' ? '/turmas/visualizar.php?id=' . (int) $matricula['turma_id'] : '/matriculas/visualizar.php?id=' . $id;
if (!confirmacaoAlunoConfere($matricula['aluno_cpf'], input('confirmacao'))) {
    flash('danger', 'O CPF digitado não confere com o do aluno. Nada foi cancelado.');
    redirect($voltarErro);
}

$pdo->beginTransaction();

$stmt = $pdo->prepare("UPDATE matriculas SET status = 'cancelada', segura_vaga = 0, data_cancelamento = ? WHERE id = ?");
$stmt->execute([$dataCancelamento, $id]);
// As pagas ficam no caixa; todas as não pagas caem, vencidas ou não.
$parcelasCanceladas = cancelarCobrancasFuturasMatricula($pdo, $id, '0000-01-01');

$pdo->commit();

registrarHistoricoAluno($pdo, (int) $matricula['aluno_id'], 'cancelamento', 'Turma ' . $matricula['turma_nome'], (int) $matricula["id"]);
registrarAtividade(
    'matriculas', 'cancelamento',
    'Matrícula cancelada: ' . $matricula['aluno_nome'] . ' na turma ' . $matricula['turma_nome'] . " ({$parcelasCanceladas} parcela(s) não paga(s) cancelada(s); as pagas ficaram)"
);

flash('success', $matricula['aluno_nome'] . ": matrícula cancelada. {$parcelasCanceladas} parcela(s) não paga(s) foram canceladas; as pagas continuam no caixa.");
redirect(input('voltar') === 'turma' ? '/turmas/visualizar.php?id=' . (int) $matricula['turma_id'] : '/matriculas/visualizar.php?id=' . $id);
