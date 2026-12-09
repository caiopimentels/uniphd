<?php
// Modal de cancelar/excluir matrícula. Sem parcela paga, vai direto ao termo
// e a matrícula é apagada. Com parcela paga, pergunta antes se as pagas vão
// junto (apaga tudo) ou ficam (cancela; só as não pagas caem). O termo avisa
// que não tem volta e pede o CPF do aluno.
// Abre com abrirCancelarMatricula(idDaMatricula, 'turma' | 'matricula').
?>
<div class="modal fade" id="modal-cancelar-matricula" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Cancelar ou excluir matrícula</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="post" id="form-cancelar-matricula">
                <input type="hidden" name="id">
                <input type="hidden" name="voltar">
                <div class="modal-body">
                    <div id="cm-carregando" class="text-muted small"></div>
                    <p class="mb-2 d-none" id="cm-cabecalho"><strong id="cm-aluno"></strong> <span class="text-muted small" id="cm-turma"></span></p>

                    <div id="cm-passo1" class="d-none">
                        <div class="alert alert-warning py-2 mb-2">
                            <i class="bi bi-exclamation-triangle"></i> Este aluno tem <strong id="cm-pagas"></strong>.
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="excluir_pagas" value="1" id="cm-excluir-pagas">
                            <label class="form-check-label" for="cm-excluir-pagas">Excluir também as parcelas pagas</label>
                        </div>
                        <div class="small text-muted mb-2" id="cm-efeito"></div>
                    </div>

                    <div id="cm-passo2" class="d-none">
                        <div class="alert alert-danger py-2">
                            <div class="fw-semibold"><i class="bi bi-exclamation-triangle"></i> Esta ação não poderá ser desfeita.</div>
                            <div class="small mt-1" id="cm-resumo"></div>
                        </div>
                        <label class="form-label mb-1" for="cm-confirmacao">Para confirmar, digite o CPF do aluno: <strong class="user-select-all" id="cm-cpf"></strong></label>
                        <input type="text" name="confirmacao" class="form-control" inputmode="numeric" autocomplete="off" id="cm-confirmacao">
                    </div>

                    <div class="small alert alert-info py-2 mb-0 mt-2 d-none" id="cm-banco"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" id="cm-voltar">Voltar</button>
                    <button type="button" class="btn btn-danger d-none" id="cm-continuar">Continuar</button>
                    <button type="submit" class="btn btn-danger d-none" id="cm-confirmar" disabled></button>
                </div>
            </form>
        </div>
    </div>
</div>
<script src="<?= e(assetUrl('/assets/js/cancelar-matricula.js')) ?>"></script>
