<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirTelaPortal('cursos');

$pdo = getDB();
$tituloPagina = 'Cursos com inscrições abertas';
$telaPortal = 'cursos';
require __DIR__ . '/../../includes/portal_header.php';
$turmasCartao = turmasAbertasPortal($pdo);
?>
<div class="pagina-cabeca">
    <span class="rotulo-portal">Inscrições abertas</span>
    <h1 class="portal-titulo">Escolha o seu próximo passo</h1>
    <p class="portal-sub mb-0">Veja as turmas com vagas, os detalhes de cada curso e garanta a sua.</p>
</div>
<?php require __DIR__ . '/../../includes/portal_bloco_turmas.php'; ?>
<?php require __DIR__ . '/../../includes/portal_footer.php'; ?>
