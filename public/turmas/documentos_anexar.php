<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirLogin();
exigirPermissaoAcao('editar_aluno', 'Seu perfil não pode anexar documentos aos alunos.');

// Anexar documentos aos alunos da turma (ex.: certificado do MEC). O navegador
// lê o texto do arquivo (PDF ou foto); aqui se descobre de qual aluno é
// (acao=identificar) e depois se guarda na ficha dele (acao=enviar).
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/turmas/listar.php');
}
$pdo = getDB();
$turmaId = (int) ($_POST['turma_id'] ?? 0);
$stmt = $pdo->prepare(
    "SELECT a.id, a.nome, a.cpf, a.ra FROM matriculas m JOIN alunos a ON a.id = m.aluno_id
     WHERE m.turma_id = ? AND m.status <> 'cancelada' GROUP BY a.id, a.nome, a.cpf, a.ra ORDER BY a.nome"
);
$stmt->execute([$turmaId]);
$alunos = $stmt->fetchAll();
$resumo = fn (array $a) => ['id' => (int) $a['id'], 'nome' => $a['nome'], 'ra' => $a['ra']];

$acao = input('acao');
if ($acao === 'identificar') {
    $texto = mb_substr((string) ($_POST['texto'] ?? ''), 0, 200000) . "\n" . (string) ($_POST['nome_arquivo'] ?? '');
    $achado = identificarAlunoNoTexto($alunos, $texto);
    responderJson(['sucesso' => true, 'aluno' => $achado ? $resumo($achado['aluno']) : null, 'por' => $achado['por'] ?? null]);
}

if ($acao === 'enviar') {
    $alunoId = (int) ($_POST['aluno_id'] ?? 0);
    $aluno = current(array_filter($alunos, fn ($a) => (int) $a['id'] === $alunoId));
    if (!$aluno) {
        responderJson(['sucesso' => false, 'mensagem' => 'Este aluno não está nesta turma.']);
    }
    $nome = input('nome');
    $r = salvarAnexoAluno($pdo, $alunoId, $nome, $_FILES['arquivo'] ?? [], ($_POST['visivel_aluno'] ?? '') === '1', false);
    if ($r['ok']) {
        registrarAtividade('alunos', 'edicao', 'Anexo "' . mb_substr(trim($nome), 0, 150) . '" guardado na ficha do aluno #' . $alunoId . ' pela turma #' . $turmaId);
    }
    responderJson(['sucesso' => $r['ok'], 'mensagem' => $r['mensagem']]);
}

responderJson(['sucesso' => false, 'mensagem' => 'Ação inválida.']);
