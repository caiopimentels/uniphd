<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirLogin();
exigirPermissaoAcao('cancelar_matricula', 'Seu perfil não pode excluir matrículas.');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/turmas/listar.php');
}

$pdo = getDB();
$id = (int) ($_POST['id'] ?? 0);

$stmt = $pdo->prepare(
    'SELECT m.*, a.nome AS aluno_nome, a.cpf AS aluno_cpf, t.nome AS turma_nome
     FROM matriculas m JOIN alunos a ON a.id = m.aluno_id JOIN turmas t ON t.id = m.turma_id
     WHERE m.id = ?'
);
$stmt->execute([$id]);
$matricula = $stmt->fetch();

if (!$matricula) {
    flash('danger', 'Matrícula não encontrada.');
    redirect('/turmas/listar.php');
}

// Excluir é para matrícula lançada por engano: apaga a matrícula e todas as
// parcelas, inclusive as pagas (o modal avisa que saem do caixa). Boleto no
// banco é baixado sozinho — ver excluirMatricula().
if (!confirmacaoAlunoConfere($matricula['aluno_cpf'], input('confirmacao'))) {
    flash('danger', 'O CPF digitado não confere com o do aluno. Nada foi excluído.');
    redirect(input('voltar') === 'turma' ? '/turmas/visualizar.php?id=' . (int) $matricula['turma_id'] : '/matriculas/visualizar.php?id=' . $id);
}

$r = excluirMatricula($pdo, $matricula);

registrarHistoricoAluno($pdo, (int) $matricula['aluno_id'], 'exclusao', 'Turma ' . $matricula['turma_nome'], null);
registrarAtividade('matriculas', 'exclusao', 'Matrícula excluída: ' . $matricula['aluno_nome'] . ' na turma ' . $matricula['turma_nome']
    . ' (' . ($r['apagadas'] + $r['guardadas']) . ' parcela(s)' . ($r['pagas'] ? ", {$r['pagas']} paga(s) saíram do caixa" : '')
    . ($r['boletos'] ? ", {$r['boletos']} boleto(s) para baixar no banco" : '') . ')');

flash('success', $matricula['aluno_nome'] . ' foi excluído da turma com sucesso.'
    . ($r['pagas'] ? " {$r['pagas']} parcela(s) paga(s) saíram do caixa." : '')
    . ($r['boletos'] ? " {$r['boletos']} boleto(s) estão sendo baixados no banco." : ''));
redirect('/turmas/visualizar.php?id=' . (int) $matricula['turma_id']);
