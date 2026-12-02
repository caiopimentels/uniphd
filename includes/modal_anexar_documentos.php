<?php
// Modal "Anexar documentos" da turma (ex.: certificado do MEC): escolhe os
// arquivos, o sistema lê cada um e liga ao aluno (pelo CPF ou nome). Lado a
// lado: arquivo — bolinha — aluno. Bolinha verde = ligado (clique desfaz);
// X vermelho = não achou (digite o nome). Guarda nos anexos da ficha.
// Precisa de $id (turma) e $alunosAnexar ([id, nome]).
?>
<style>
    #modal-anexar .anx-solta { border: 2px dashed var(--bs-border-color); border-radius: 10px; padding: 18px; text-align: center; cursor: pointer; color: var(--bs-secondary-color); transition: border-color .15s, background .15s; }
    #modal-anexar .anx-solta:hover, #modal-anexar .anx-solta.sobre { border-color: var(--bs-success); background: var(--bs-success-bg-subtle); }
    #modal-anexar .anx-linha { display: grid; grid-template-columns: 1fr 76px 1fr; align-items: center; margin-top: 14px; }
    #modal-anexar .anx-caixa { border: 1px solid var(--bs-border-color); border-radius: 10px; padding: 10px 12px; min-height: 84px; display: flex; gap: 12px; align-items: center; background: var(--bs-body-bg); }
    #modal-anexar .anx-linha[data-estado=ok] .anx-caixa, #modal-anexar .anx-linha[data-estado=feito] .anx-caixa { border-color: var(--bs-success); }
    #modal-anexar .anx-linha[data-estado=erro] .anx-caixa { border-color: var(--bs-danger); }
    #modal-anexar .anx-miniatura { width: 56px; height: 64px; flex: none; border-radius: 6px; border: 1px solid var(--bs-border-color); background: var(--bs-tertiary-bg) center / cover no-repeat; display: flex; align-items: center; justify-content: center; color: var(--bs-secondary-color); font-size: 22px; cursor: pointer; }
    #modal-anexar .anx-nome { font-weight: 600; word-break: break-word; line-height: 1.25; }
    #modal-anexar .anx-ligacao { position: relative; height: 100%; display: flex; align-items: center; justify-content: center; }
    #modal-anexar .anx-ligacao::before { content: ""; position: absolute; left: 0; right: 0; top: 50%; border-top: 2px dashed var(--bs-border-color); }
    #modal-anexar .anx-linha[data-estado=ok] .anx-ligacao::before, #modal-anexar .anx-linha[data-estado=feito] .anx-ligacao::before { border-top: 2px solid var(--bs-success); }
    #modal-anexar .anx-bolinha { position: relative; width: 36px; height: 36px; border-radius: 50%; border: 0; display: flex; align-items: center; justify-content: center; font-size: 20px; background: var(--bs-tertiary-bg); color: var(--bs-secondary-color); padding: 0; }
    #modal-anexar .anx-linha[data-estado=ok] .anx-bolinha { background: var(--bs-success); color: #fff; cursor: pointer; }
    #modal-anexar .anx-linha[data-estado=ok] .anx-bolinha:hover { background: var(--bs-danger); }
    #modal-anexar .anx-bolinha .anx-desfaz, #modal-anexar .anx-linha[data-estado=ok] .anx-bolinha:hover .anx-icone { display: none; }
    #modal-anexar .anx-linha[data-estado=ok] .anx-bolinha:hover .anx-desfaz { display: inline; }
    #modal-anexar .anx-linha[data-estado=sem] .anx-bolinha { background: var(--bs-danger-bg-subtle); color: var(--bs-danger); }
    #modal-anexar .anx-linha[data-estado=feito] .anx-bolinha { background: var(--bs-success); color: #fff; }
    #modal-anexar .anx-linha[data-estado=erro] .anx-bolinha { background: var(--bs-danger); color: #fff; }
    #modal-anexar .anx-tirar { margin-left: auto; align-self: flex-start; }
    @media (max-width: 767px) {
        #modal-anexar .anx-linha { grid-template-columns: 1fr; }
        #modal-anexar .anx-ligacao { height: 46px; }
        #modal-anexar .anx-ligacao::before { left: 50%; right: auto; top: 0; bottom: 0; border-top: 0 !important; border-left: 2px dashed var(--bs-border-color); }
        #modal-anexar .anx-linha[data-estado=ok] .anx-ligacao::before, #modal-anexar .anx-linha[data-estado=feito] .anx-ligacao::before { border-left: 2px solid var(--bs-success); }
    }
</style>
<div class="modal fade" id="modal-anexar" tabindex="-1" data-bs-backdrop="static" data-turma="<?= (int) $id ?>">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-paperclip"></i> Anexar documentos aos alunos</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 align-items-end mb-3">
                    <div class="col-md-6">
                        <label class="form-label" for="anx-nome-doc">Nome do documento</label>
                        <input type="text" id="anx-nome-doc" class="form-control" maxlength="150" value="Certificado de conclusão (MEC)">
                    </div>
                    <div class="col-md-6">
                        <div class="form-check form-switch mb-2">
                            <input type="checkbox" class="form-check-input" role="switch" id="anx-visivel" checked>
                            <label class="form-check-label" for="anx-visivel">O aluno vê e baixa no portal</label>
                        </div>
                    </div>
                </div>
                <label class="anx-solta d-block" id="anx-solta">
                    <input type="file" id="anx-arquivos" class="d-none" multiple accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
                    <i class="bi bi-cloud-arrow-up fs-3 d-block"></i>
                    <strong>Escolha os arquivos</strong> ou arraste para cá — PDF, JPG ou PNG, um ou vários
                </label>
                <div id="anx-lista"></div>
                <datalist id="anx-alunos">
                    <?php foreach ($alunosAnexar as $a): ?><option value="<?= e($a['nome']) ?>"></option><?php endforeach; ?>
                </datalist>
            </div>
            <div class="modal-footer">
                <span class="small text-muted me-auto" id="anx-resumo"></span>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Fechar</button>
                <button type="button" class="btn btn-brand" id="anx-enviar" disabled><i class="bi bi-paperclip"></i> Anexar</button>
            </div>
        </div>
    </div>
</div>
<script>window.ANEXAR_ALUNOS = <?= json_encode($alunosAnexar, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<script src="/assets/js/anexar-documentos.js"></script>
