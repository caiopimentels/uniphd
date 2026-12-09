// Modal de cancelar/excluir matrícula (includes/modal_cancelar_matricula.php).
(() => {
    const modal = document.getElementById('modal-cancelar-matricula');
    if (!modal) return;
    const form = document.getElementById('form-cancelar-matricula');
    const $ = (id) => document.getElementById(id);
    const dinheiro = (v) => Number(v).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
    const mostrar = (id, sim) => $(id).classList.toggle('d-none', !sim);
    let dados = null;

    // Apaga tudo quando não há parcela paga ou quando marcou para as pagas irem junto.
    const apagaTudo = () => !dados.pagas.qtd || $('cm-excluir-pagas').checked;

    function atualizar() {
        const tudo = apagaTudo();
        $('cm-efeito').textContent = tudo
            ? 'A matrícula e todas as parcelas serão apagadas, inclusive as pagas.'
            : 'A matrícula será cancelada: caem as ' + dados.abertas.qtd + ' parcela(s) não paga(s) (' + dinheiro(dados.abertas.total) + ') e as pagas continuam no caixa.';
        const b = dados.abertas.boletos;
        $('cm-banco').innerHTML = '<i class="bi bi-bank"></i> ' + b + ' boleto(s) já registrado(s) no banco vão cair: o sistema pede a baixa no banco sozinho, sem precisar fazer nada no app do Itaú.';
        mostrar('cm-banco', b > 0);
    }

    function passo(n) {
        mostrar('cm-passo1', n === 1);
        mostrar('cm-passo2', n === 2);
        mostrar('cm-continuar', n === 1);
        mostrar('cm-confirmar', n === 2);
        if (n !== 2) return;
        const tudo = apagaTudo();
        const total = dados.abertas.qtd + dados.pagas.qtd;
        $('cm-resumo').innerHTML = tudo
            ? 'A matrícula de <strong>' + escapeHtml(dados.aluno) + '</strong> e ' + (total ? 'todas as ' + total + ' parcela(s)' : 'ela') + ' serão apagadas'
                + (dados.pagas.qtd ? ', inclusive ' + dados.pagas.qtd + ' paga(s) (' + dinheiro(dados.pagas.total) + '), que saem do caixa' : '') + '.'
            : 'A matrícula de <strong>' + escapeHtml(dados.aluno) + '</strong> será cancelada e ' + dados.abertas.qtd + ' parcela(s) não paga(s) ('
                + dinheiro(dados.abertas.total) + ') serão canceladas. As ' + dados.pagas.qtd + ' paga(s) continuam no caixa.';
        $('cm-confirmar').textContent = tudo ? 'Excluir matrícula' : 'Cancelar matrícula';
        form.action = tudo ? '/matriculas/excluir.php' : '/matriculas/cancelar.php';
        form.confirmacao.value = '';
        conferir();
        setTimeout(() => form.confirmacao.focus(), 50);
    }

    // Libera o botão quando o CPF confere (o servidor confere de novo).
    function conferir() {
        $('cm-confirmar').disabled = form.confirmacao.value.replace(/\D/g, '') !== dados.cpf.replace(/\D/g, '');
    }

    function preencher() {
        $('cm-aluno').textContent = dados.aluno;
        $('cm-turma').textContent = '· ' + dados.turma;
        $('cm-cpf').textContent = dados.cpf;
        $('cm-pagas').textContent = dados.pagas.qtd + ' parcela(s) paga(s) (' + dinheiro(dados.pagas.total) + ')';
        // Matrícula já cancelada ou concluída não tem o que cancelar: só excluir tudo.
        const check = $('cm-excluir-pagas');
        check.checked = !dados.pode_cancelar;
        check.disabled = !dados.pode_cancelar;
        mostrar('cm-cabecalho', true);
        atualizar();
        passo(dados.pagas.qtd ? 1 : 2);
    }

    $('cm-excluir-pagas').addEventListener('change', atualizar);
    form.confirmacao.addEventListener('input', conferir);
    form.addEventListener('submit', (ev) => {
        if ($('cm-passo2').classList.contains('d-none') || $('cm-confirmar').disabled) { ev.preventDefault(); return; }
        $('cm-confirmar').disabled = true; // evita clique duplo
    });
    $('cm-continuar').addEventListener('click', () => passo(2));
    $('cm-voltar').addEventListener('click', () => {
        if (dados && dados.pagas.qtd && !$('cm-passo2').classList.contains('d-none')) passo(1);
        else bootstrap.Modal.getInstance(modal).hide();
    });

    window.abrirCancelarMatricula = (id, voltar) => {
        form.elements.id.value = id;
        form.elements.voltar.value = voltar || '';
        dados = null;
        $('cm-carregando').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Carregando…';
        mostrar('cm-carregando', true);
        ['cm-cabecalho', 'cm-passo1', 'cm-passo2', 'cm-banco', 'cm-continuar', 'cm-confirmar'].forEach((el) => mostrar(el, false));
        bootstrap.Modal.getOrCreateInstance(modal).show();
        fetch('/matriculas/cancelar_dados.php?id=' + encodeURIComponent(id), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then((r) => r.json())
            .then((r) => {
                if (!r.sucesso) throw new Error(r.mensagem || 'Não deu para carregar.');
                dados = r;
                mostrar('cm-carregando', false);
                preencher();
            })
            .catch((e) => { $('cm-carregando').textContent = e.message || 'Não deu para carregar.'; });
    };
})();
