<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirPortal();

// Aparência geral do portal: cor de fundo, cor de destaque, fontes, botões,
// topo, largura e animações. Abre no painel do editor visual (?embed=1);
// cada mudança vai como rascunho para a prévia até salvar.
$pdo = getDB();
$embed = !empty($_GET['embed']) || !empty($_POST['embed']);
$config = buscarConfiguracoes($pdo);
$salva = normalizarAparenciaPortal(json_decode((string) ($config['portal_aparencia'] ?? ''), true) ?: []);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fundo = input('fundo') === 'outro' ? input('fundo_cor') : input('fundo');
    $destaque = input('destaque') === 'outro' ? input('destaque_cor') : input('destaque');
    $nova = normalizarAparenciaPortal([
        'fundo' => $fundo, 'destaque' => $destaque, 'fonte_titulo' => input('fonte_titulo'), 'fonte_texto' => input('fonte_texto'),
        'botao' => input('botao'), 'topo' => input('topo'), 'largura' => input('largura'), 'animacoes' => isset($_POST['animacoes']),
    ]);
    if (isset($_POST['rascunho'])) {
        $_SESSION['portal_aparencia_rascunho'] = $nova;
        responderJson(['ok' => true]);
    }
    if (isset($_POST['padrao'])) {
        $nova = normalizarAparenciaPortal([]);
    }
    $pdo->prepare('UPDATE configuracoes SET portal_aparencia = ? WHERE id = 1')->execute([json_encode($nova, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    unset($_SESSION['portal_aparencia_rascunho']);
    registrarAtividade('portal', 'edicao', 'Aparência do portal alterada');
    flash('success', isset($_POST['padrao']) ? 'Aparência voltou ao padrão.' : 'Aparência salva. Já está no portal.');
    redirect('/configuracoes/portal_aparencia.php' . ($embed ? '?embed=1&salvo=1' : ''));
}

$a = $salva;
$pageTitle = 'Aparência do portal';
$pageBreadcrumb = 'Portal · Site do portal';
$activeMenu = 'portal';
$layoutEmbutido = $embed;
require __DIR__ . '/../../includes/layout_header.php';
$fundoOutro = !array_key_exists($a['fundo'], temasFundoPortal());
$destaqueOutro = $a['destaque'] !== '' && !array_key_exists($a['destaque'], coresDestaquePortal());
?>
<style>
    .amostras { display: grid; grid-template-columns: repeat(auto-fill, minmax(118px, 1fr)); gap: 8px; }
    .amostra { display: block; cursor: pointer; border: 2px solid var(--border, #e6e8eb); border-radius: 10px; padding: 6px; text-align: center; font-size: .78rem; line-height: 1.2; height: 100%; }
    .amostra .cor { display: block; height: 34px; border-radius: 6px; margin-bottom: 5px; border: 1px solid rgba(0,0,0,.1); }
    input:checked + .amostra { border-color: var(--accent); background: var(--accent-soft); }
    .amostra-fonte { font-size: 1.15rem; display: block; margin-bottom: 2px; }
    .barra-salvar-embutida { position: sticky; bottom: 0; z-index: 5; display: flex; align-items: center; gap: 10px; padding: 12px 14px; margin: 0 -16px -24px;
        background: var(--bs-body-bg); border-top: 1px solid var(--border, #e6e8eb); }
</style>
<link href="https://fonts.googleapis.com/css2?<?= implode('&', array_map(fn ($f) => 'family=' . str_replace(' ', '+', $f) . ':wght@600', array_keys(fontesTituloPortal()))) ?>&display=swap" rel="stylesheet">

<form method="post" id="form-aparencia">
    <?php if ($embed): ?><input type="hidden" name="embed" value="1"><?php endif; ?>

    <div class="secao">
        <div class="secao-titulo"><i class="bi bi-palette"></i> Cor de fundo</div>
        <div class="amostras">
            <?php foreach (temasFundoPortal() as $cor => $rotulo): ?>
                <div><input type="radio" class="btn-check" name="fundo" id="fundo_<?= substr($cor, 1) ?>" value="<?= $cor ?>" <?= $a['fundo'] === $cor ? 'checked' : '' ?>>
                    <label class="amostra" for="fundo_<?= substr($cor, 1) ?>"><span class="cor" style="background: <?= $cor ?>"></span><?= e($rotulo) ?></label></div>
            <?php endforeach; ?>
            <div><input type="radio" class="btn-check" name="fundo" id="fundo_outro" value="outro" <?= $fundoOutro ? 'checked' : '' ?>>
                <label class="amostra" for="fundo_outro"><input type="color" name="fundo_cor" class="form-control form-control-color w-100 mb-1" style="height: 34px" value="<?= e($a['fundo']) ?>" onclick="document.getElementById('fundo_outro').checked = true">Outra (escura)</label></div>
        </div>
        <div class="form-text">O portal usa fundo escuro; uma cor clara demais volta para o petróleo.</div>
    </div>

    <div class="secao">
        <div class="secao-titulo"><i class="bi bi-stars"></i> Cor de destaque <span class="text-muted small fw-normal ms-2">— botões, preços, detalhes</span></div>
        <div class="amostras">
            <?php foreach (coresDestaquePortal() as $cor => $rotulo): $amostra = $cor ?: 'color-mix(in oklab, ' . e($config['portal_cor_primaria'] ?: $config['cor_primaria'] ?: '#817c04') . ' 22%, #fae952)'; ?>
                <div><input type="radio" class="btn-check" name="destaque" id="destaque_<?= $cor ? substr($cor, 1) : 'auto' ?>" value="<?= $cor ?>" <?= $a['destaque'] === $cor ? 'checked' : '' ?>>
                    <label class="amostra" for="destaque_<?= $cor ? substr($cor, 1) : 'auto' ?>"><span class="cor" style="background: <?= $amostra ?>"></span><?= e($rotulo) ?></label></div>
            <?php endforeach; ?>
            <div><input type="radio" class="btn-check" name="destaque" id="destaque_outro" value="outro" <?= $destaqueOutro ? 'checked' : '' ?>>
                <label class="amostra" for="destaque_outro"><input type="color" name="destaque_cor" class="form-control form-control-color w-100 mb-1" style="height: 34px" value="<?= e($a['destaque'] ?: '#fae952') ?>" onclick="document.getElementById('destaque_outro').checked = true">Outra</label></div>
        </div>
    </div>

    <div class="secao">
        <div class="secao-titulo"><i class="bi bi-fonts"></i> Fontes</div>
        <label class="form-label">Títulos</label>
        <div class="amostras mb-3">
            <?php foreach (fontesTituloPortal() as $fonte => $rotulo): $idf = 'ft_' . md5($fonte); ?>
                <div><input type="radio" class="btn-check" name="fonte_titulo" id="<?= $idf ?>" value="<?= e($fonte) ?>" <?= $a['fonte_titulo'] === $fonte ? 'checked' : '' ?>>
                    <label class="amostra" for="<?= $idf ?>"><span class="amostra-fonte" style="font-family: '<?= e($fonte) ?>'">Estética</span><?= e($rotulo) ?></label></div>
            <?php endforeach; ?>
        </div>
        <label class="form-label">Textos</label>
        <select name="fonte_texto" class="form-select" style="max-width: 360px">
            <?php foreach (fontesTextoPortal() as $fonte => $rotulo): ?><option value="<?= e($fonte) ?>" <?= $a['fonte_texto'] === $fonte ? 'selected' : '' ?>><?= e($rotulo) ?></option><?php endforeach; ?>
        </select>
    </div>

    <div class="secao">
        <div class="secao-titulo"><i class="bi bi-ui-radios"></i> Botões, topo e largura</div>
        <div class="row g-3">
            <div class="col-md-6"><label class="form-label">Cantos dos botões</label>
                <div class="btn-group w-100"><?php foreach (botoesPortal() as $valor => $rotulo): ?>
                    <input type="radio" class="btn-check" name="botao" id="botao_<?= $valor ?>" value="<?= $valor ?>" <?= $a['botao'] === (string) $valor ? 'checked' : '' ?>><label class="btn btn-outline-secondary btn-sm" for="botao_<?= $valor ?>"><?= e($rotulo) ?></label>
                <?php endforeach; ?></div></div>
            <div class="col-md-6"><label class="form-label">Topo (menu)</label>
                <div class="btn-group w-100">
                    <input type="radio" class="btn-check" name="topo" id="topo_escuro" value="escuro" <?= $a['topo'] === 'escuro' ? 'checked' : '' ?>><label class="btn btn-outline-secondary btn-sm" for="topo_escuro">Escuro, junto da página</label>
                    <input type="radio" class="btn-check" name="topo" id="topo_claro" value="claro" <?= $a['topo'] === 'claro' ? 'checked' : '' ?>><label class="btn btn-outline-secondary btn-sm" for="topo_claro">Claro</label>
                </div></div>
            <div class="col-md-6"><label class="form-label">Largura do conteúdo</label>
                <div class="btn-group w-100">
                    <input type="radio" class="btn-check" name="largura" id="largura_normal" value="normal" <?= $a['largura'] === 'normal' ? 'checked' : '' ?>><label class="btn btn-outline-secondary btn-sm" for="largura_normal">Normal</label>
                    <input type="radio" class="btn-check" name="largura" id="largura_larga" value="larga" <?= $a['largura'] === 'larga' ? 'checked' : '' ?>><label class="btn btn-outline-secondary btn-sm" for="largura_larga">Mais larga</label>
                </div></div>
            <div class="col-md-6 d-flex align-items-end"><div class="form-check form-switch"><input type="checkbox" class="form-check-input" role="switch" name="animacoes" id="animacoes" <?= $a['animacoes'] ? 'checked' : '' ?>><label class="form-check-label" for="animacoes">Animações (aparecer suave, zoom da abertura)</label></div></div>
        </div>
    </div>

    <?php if ($embed): ?>
        <div class="barra-salvar-embutida">
            <button type="submit" name="padrao" value="1" class="btn btn-sm btn-outline-secondary" formnovalidate>Voltar ao padrão</button>
            <span class="small text-muted" id="status-rascunho"></span>
            <button type="submit" class="btn btn-brand ms-auto"><i class="bi bi-check-lg"></i> Salvar</button>
        </div>
    <?php else: ?>
        <div class="d-flex gap-2"><button type="submit" class="btn btn-brand"><i class="bi bi-check-lg"></i> Salvar</button>
            <button type="submit" name="padrao" value="1" class="btn btn-outline-secondary">Voltar ao padrão</button></div>
    <?php endif; ?>
</form>

<script>
// Cada mudança vai como rascunho e a prévia do editor visual se atualiza.
(() => {
    const form = document.getElementById('form-aparencia');
    const status = document.getElementById('status-rascunho');
    let espera = null;
    const enviar = async () => {
        const dados = new FormData(form);
        dados.append('rascunho', '1');
        await fetch(location.pathname, { method: 'POST', body: dados }).catch(() => null);
        if (status) status.textContent = 'Prévia atualizada — falta salvar.';
        window.parent?.atualizarPrevia?.();
    };
    form.addEventListener('input', () => { clearTimeout(espera); espera = setTimeout(enviar, 350); });
    <?php if (!empty($_GET['salvo'])): ?>window.parent?.blocoSalvo?.();<?php endif; ?>
})();
</script>
<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>
