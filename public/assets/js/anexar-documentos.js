// Anexar documentos aos alunos da turma (includes/modal_anexar_documentos.php).
// Cada arquivo é lido aqui no navegador — PDF com texto pelo pdf.js; foto ou
// PDF escaneado pelo Tesseract (leitura de imagem, roda no próprio computador,
// o arquivo não vai para fora). As duas ficam no próprio sistema
// (/assets/vendor/leitura, com o português), sem baixar de fora. O texto vai para o servidor, que diz de
// qual aluno da turma ele é (CPF ou nome). Depois, "Anexar" guarda cada
// arquivo na ficha do aluno ligado.
(() => {
    const modal = document.getElementById('modal-anexar');
    if (!modal) return;
    const turma = modal.dataset.turma;
    const lista = document.getElementById('anx-lista');
    const botao = document.getElementById('anx-enviar');
    const resumo = document.getElementById('anx-resumo');
    const entrada = document.getElementById('anx-arquivos');
    const solta = document.getElementById('anx-solta');
    const esc = (t) => (window.escapeHtml ? window.escapeHtml(t) : String(t ?? '').replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`));
    const TAMANHO_MAXIMO = 15 * 1024 * 1024;
    const TIPOS = ['application/pdf', 'image/jpeg', 'image/png'];
    const itens = [];
    let fila = Promise.resolve();
    let enviando = false;
    let recarregar = false;

    // ---- Bibliotecas de leitura: só carregam quando o modal é usado.
    const scripts = {};
    const carregar = (src) => scripts[src] || (scripts[src] = new Promise((ok, falha) => {
        const s = document.createElement('script');
        s.src = src;
        s.onload = ok;
        s.onerror = () => { delete scripts[src]; falha(new Error('a ferramenta de leitura não carregou')); };
        document.head.appendChild(s);
    }));
    // Endereço completo: o leitor de imagem roda num "worker" que não entende caminho relativo.
    const PASTA = location.origin + '/assets/vendor/leitura';
    const pdfjs = async () => {
        await carregar(PASTA + '/pdf.min.js');
        window.pdfjsLib.GlobalWorkerOptions.workerSrc = PASTA + '/pdf.worker.min.js';
        return window.pdfjsLib;
    };
    let leitor = null;
    let progressoLeitura = null;
    const tesseract = () => leitor || (leitor = (async () => {
        await carregar(PASTA + '/tesseract.min.js');
        return window.Tesseract.createWorker('por', 1, {
            workerPath: PASTA + '/worker.min.js',
            corePath: PASTA + '/core',
            langPath: PASTA + '/lang',
            gzip: false,
            logger: (m) => { if (progressoLeitura && m.status === 'recognizing text') progressoLeitura(Math.round(m.progress * 100)); },
        });
    })().catch((e) => { leitor = null; throw e; }));

    async function lerImagem(imagem, item) {
        progressoLeitura = (p) => mostrar(item, { lendo: `Lendo a imagem… ${p}%` });
        mostrar(item, { lendo: 'Preparando a leitura da imagem…' });
        const worker = await tesseract();
        const { data } = await worker.recognize(imagem);
        progressoLeitura = null;
        return data.text || '';
    }

    async function lerArquivo(item) {
        if (item.arquivo.type !== 'application/pdf') {
            item.miniatura = item.url;
            mostrar(item);
            return lerImagem(item.arquivo, item);
        }
        const lib = await pdfjs();
        const pdf = await lib.getDocument({ data: await item.arquivo.arrayBuffer() }).promise;
        const pagina1 = await pdf.getPage(1);
        item.miniatura = await desenharPagina(pagina1, 0.4).then((c) => c.toDataURL('image/jpeg', 0.7)).catch(() => null);
        mostrar(item);
        let texto = '';
        for (let n = 1; n <= Math.min(pdf.numPages, 5); n++) {
            const pagina = n === 1 ? pagina1 : await pdf.getPage(n);
            const conteudo = await pagina.getTextContent();
            texto += conteudo.items.map((i) => i.str).join(' ') + '\n';
        }
        // PDF escaneado (só imagem, sem texto): lê a 1ª página como foto.
        if (texto.replace(/[^A-Za-zÀ-ú0-9]/g, '').length < 20) {
            texto += await lerImagem(await desenharPagina(pagina1, 2.5), item);
        }
        return texto;
    }

    async function desenharPagina(pagina, escala) {
        const vista = pagina.getViewport({ scale: escala });
        const tela = document.createElement('canvas');
        tela.width = Math.ceil(vista.width);
        tela.height = Math.ceil(vista.height);
        const ctx = tela.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, tela.width, tela.height);
        await pagina.render({ canvasContext: ctx, viewport: vista }).promise;
        return tela;
    }

    const postar = async (dados) => {
        const resposta = await fetch('/turmas/documentos_anexar.php', { method: 'POST', body: dados, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        const r = await resposta.json().catch(() => ({ sucesso: false, mensagem: 'Resposta inválida do servidor.' }));
        if (!r.sucesso) throw new Error(r.mensagem || 'Não foi possível.');
        return r;
    };

    async function identificar(item) {
        let texto = '';
        let aviso = '';
        try {
            texto = await lerArquivo(item);
        } catch (e) {
            aviso = 'Não deu para ler o arquivo (' + (e.message || 'erro') + '). Escolha o aluno.';
        }
        const dados = new FormData();
        dados.append('acao', 'identificar');
        dados.append('turma_id', turma);
        dados.append('texto', texto.slice(0, 200000));
        dados.append('nome_arquivo', item.arquivo.name.replace(/\.[a-z0-9]+$/i, '').replace(/[_\-.]+/g, ' '));
        try {
            const r = await postar(dados);
            if (r.aluno) {
                ligar(item, r.aluno, r.por);
                return;
            }
        } catch (e) {
            aviso = e.message;
        }
        item.estado = 'sem';
        item.aviso = aviso || '';
        mostrar(item);
    }

    function ligar(item, aluno, por) {
        item.aluno = aluno;
        item.por = por;
        item.estado = 'ok';
        item.aviso = '';
        mostrar(item);
        redesenharLigados(item);
    }

    // Aviso de "aluno em mais de um arquivo" nas outras linhas.
    const redesenharLigados = (exceto) => itens.filter((i) => i !== exceto && i.estado === 'ok').forEach((i) => mostrar(i));

    function desligar(item) {
        item.aluno = null;
        item.estado = 'sem';
        item.aviso = 'Desvinculado. Digite o nome do aluno certo.';
        mostrar(item);
        redesenharLigados(item);
        item.el.querySelector('.anx-escolher')?.focus();
    }

    function tamanho(bytes) {
        return bytes > 1024 * 1024 ? (bytes / 1024 / 1024).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    const textoPor = { cpf: 'achado pelo CPF', nome: 'achado pelo nome', manual: 'escolhido por você' };

    function mostrar(item, extra = {}) {
        const el = item.el;
        el.dataset.estado = extra.lendo ? 'lendo' : item.estado;
        const ehPdf = item.arquivo.type === 'application/pdf';
        const icone = {
            lendo: '<span class="spinner-border spinner-border-sm"></span>',
            ok: '<i class="bi bi-check-lg anx-icone"></i><i class="bi bi-x-lg anx-desfaz"></i>',
            sem: '<i class="bi bi-x-lg"></i>',
            enviando: '<span class="spinner-border spinner-border-sm"></span>',
            feito: '<i class="bi bi-check2-all"></i>',
            erro: '<i class="bi bi-exclamation-lg"></i>',
        }[el.dataset.estado];
        const daRemover = !['enviando', 'feito'].includes(item.estado);

        let direita;
        if (extra.lendo || item.estado === 'lendo') {
            direita = `<div class="text-muted small">${esc(extra.lendo || 'Lendo o arquivo…')}</div>`;
        } else if (item.estado === 'sem') {
            direita = `<div class="w-100">
                <div class="small fw-semibold text-danger mb-1">Não identificado</div>
                <div class="typeahead">
                    <input type="text" class="form-control form-control-sm anx-escolher" autocomplete="off" placeholder="Digite o nome ou o CPF do aluno da turma">
                    <div class="typeahead-lista d-none"></div>
                </div>
                <div class="small text-muted mt-1">${esc(item.aviso)}</div></div>`;
        } else {
            const repetido = item.estado === 'ok' && itens.some((i) => i !== item && i.aluno?.id === item.aluno?.id && i.estado !== 'feito');
            const situacao = {
                ok: `<span class="text-success">${esc(textoPor[item.por] || '')}</span>${repetido ? '<div class="text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> Este aluno está em mais de um arquivo da lista</div>' : ''}`,
                enviando: 'Anexando…',
                feito: '<span class="text-success fw-semibold">Anexado na ficha do aluno</span>',
                erro: `<span class="text-danger">${esc(item.aviso)}</span>`,
            }[item.estado];
            direita = `<div><div class="anx-nome">${esc(item.aluno?.nome || '')}</div>
                <div class="small text-muted">${item.aluno?.ra ? 'RA ' + esc(item.aluno.ra) + ' · ' : ''}${situacao}</div></div>`;
        }

        el.innerHTML = `
            <div class="anx-caixa">
                <div class="anx-miniatura" title="Abrir o arquivo" ${item.miniatura ? `style="background-image:url('${item.miniatura}')"` : ''}>${item.miniatura ? '' : `<i class="bi ${ehPdf ? 'bi-file-earmark-pdf' : 'bi-image'}"></i>`}</div>
                <div style="min-width: 0;">
                    <div class="anx-nome">${esc(item.arquivo.name)}</div>
                    <div class="small text-muted">${ehPdf ? 'PDF' : 'Imagem'} · ${tamanho(item.arquivo.size)}</div>
                    <a href="${item.url}" target="_blank" rel="noopener" class="small"><i class="bi bi-box-arrow-up-right"></i> Abrir</a>
                </div>
                ${daRemover ? '<button type="button" class="btn btn-sm btn-link text-danger anx-tirar" title="Tirar este arquivo da lista"><i class="bi bi-trash"></i></button>' : ''}
            </div>
            <div class="anx-ligacao"><button type="button" class="anx-bolinha" ${el.dataset.estado === 'ok' ? 'title="Clique para desvincular"' : 'tabindex="-1"'}>${icone}</button></div>
            <div class="anx-caixa">${direita}</div>`;

        el.querySelector('.anx-miniatura').onclick = () => window.open(item.url, '_blank', 'noopener');
        el.querySelector('.anx-tirar')?.addEventListener('click', () => tirar(item));
        if (el.dataset.estado === 'ok') el.querySelector('.anx-bolinha').onclick = () => desligar(item);
        const escolher = el.querySelector('.anx-escolher');
        if (escolher) buscaAluno(item, escolher, el.querySelector('.typeahead-lista'));
        atualizarResumo();
    }

    // Busca o aluno entre os desta turma enquanto digita; clicar num nome
    // liga o arquivo a ele.
    function buscaAluno(item, campo, lista) {
        let espera = null;
        let achados = [];
        const fechar = () => lista.classList.add('d-none');
        // A lista é fixa na tela, colada no campo: abre para baixo, ou para
        // cima se não couber embaixo.
        const posicionar = () => {
            if (lista.classList.contains('d-none')) return;
            const r = campo.getBoundingClientRect();
            const altura = Math.min(lista.scrollHeight, 260);
            const cabeEmbaixo = r.bottom + 4 + altura <= window.innerHeight;
            lista.style.left = r.left + 'px';
            lista.style.width = r.width + 'px';
            lista.style.top = (cabeEmbaixo ? r.bottom + 4 : Math.max(4, r.top - 4 - altura)) + 'px';
        };
        const pintar = (html) => { lista.innerHTML = html; lista.classList.remove('d-none'); posicionar(); };
        modal.querySelector('.modal-body').addEventListener('scroll', posicionar);
        window.addEventListener('resize', posicionar);
        campo.addEventListener('input', () => {
            clearTimeout(espera);
            const termo = campo.value.trim();
            if (termo.length < 2) {
                fechar();
                return;
            }
            espera = setTimeout(async () => {
                const dados = new FormData();
                dados.append('acao', 'buscar');
                dados.append('turma_id', turma);
                dados.append('termo', termo);
                try {
                    achados = (await postar(dados)).alunos;
                } catch (e) {
                    pintar(`<div class="typeahead-vazio">${esc(e.message)}</div>`);
                    return;
                }
                if (campo.value.trim() !== termo) return;
                pintar(achados.length
                    ? achados.map((a, i) => `<button type="button" class="typeahead-item" data-i="${i}"><span class="typeahead-nome">${esc(a.nome)}</span>`
                        + (a.ra ? `<span class="typeahead-meta">RA ${esc(a.ra)}</span>` : '') + '</button>').join('')
                    : '<div class="typeahead-vazio">Nenhum aluno desta turma com esse nome ou CPF.</div>');
            }, 250);
        });
        lista.addEventListener('mousedown', (e) => e.preventDefault()); // não perde o foco antes do clique
        lista.addEventListener('click', (e) => {
            const botao = e.target.closest('.typeahead-item');
            if (botao) ligar(item, achados[+botao.dataset.i], 'manual');
        });
        campo.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (achados.length && !lista.classList.contains('d-none')) ligar(item, achados[0], 'manual');
            } else if (e.key === 'Escape') {
                fechar();
            }
        });
        campo.addEventListener('blur', fechar);
    }

    function tirar(item) {
        URL.revokeObjectURL(item.url);
        item.el.remove();
        itens.splice(itens.indexOf(item), 1);
        redesenharLigados(item);
        atualizarResumo();
    }

    function atualizarResumo() {
        const prontos = itens.filter((i) => i.estado === 'ok' || i.estado === 'erro');
        const ligados = itens.filter((i) => i.aluno && i.estado !== 'feito');
        const feitos = itens.filter((i) => i.estado === 'feito').length;
        const sem = itens.filter((i) => i.estado === 'sem').length;
        const lendo = itens.filter((i) => i.estado === 'lendo').length;
        const partes = [];
        if (lendo) partes.push(`lendo ${lendo} arquivo(s)…`);
        if (ligados.length) partes.push(`${ligados.length} vinculado(s)`);
        if (sem) partes.push(`${sem} sem aluno (fica de fora)`);
        if (feitos) partes.push(`${feitos} anexado(s)`);
        resumo.textContent = partes.join(' · ');
        botao.disabled = enviando || !prontos.length;
        botao.innerHTML = `<i class="bi bi-paperclip"></i> Anexar${prontos.length ? ` a ${new Set(prontos.map((i) => i.aluno.id)).size} aluno(s)` : ''}`;
    }

    function adicionar(arquivos) {
        for (const arquivo of arquivos) {
            const el = document.createElement('div');
            el.className = 'anx-linha';
            lista.appendChild(el);
            const item = { arquivo, el, url: URL.createObjectURL(arquivo), estado: 'lendo', aluno: null, por: null, aviso: '', miniatura: null };
            itens.push(item);
            if (!TIPOS.includes(arquivo.type) || arquivo.size > TAMANHO_MAXIMO) {
                item.estado = 'sem';
                item.aviso = !TIPOS.includes(arquivo.type) ? 'Tipo não aceito: envie PDF, JPG ou PNG.' : 'Arquivo passa de 15 MB.';
                mostrar(item);
                el.querySelector('.anx-escolher')?.setAttribute('disabled', '');
                item.estado = 'invalido';
                continue;
            }
            mostrar(item);
            // Um por vez: a leitura de imagem é pesada.
            fila = fila.then(() => identificar(item)).catch(() => {});
        }
        atualizarResumo();
    }

    entrada.addEventListener('change', () => { adicionar([...entrada.files]); entrada.value = ''; });
    ['dragenter', 'dragover'].forEach((t) => solta.addEventListener(t, (e) => { e.preventDefault(); solta.classList.add('sobre'); }));
    ['dragleave', 'drop'].forEach((t) => solta.addEventListener(t, (e) => { e.preventDefault(); solta.classList.remove('sobre'); }));
    solta.addEventListener('drop', (e) => adicionar([...e.dataTransfer.files]));

    botao.addEventListener('click', async () => {
        const nome = document.getElementById('anx-nome-doc').value.trim();
        if (!nome) {
            resumo.textContent = 'Dê um nome ao documento (ex.: Certificado de conclusão (MEC)).';
            document.getElementById('anx-nome-doc').focus();
            return;
        }
        const visivel = document.getElementById('anx-visivel').checked ? '1' : '0';
        enviando = true;
        for (const item of itens.filter((i) => i.estado === 'ok' || i.estado === 'erro')) {
            item.estado = 'enviando';
            mostrar(item);
            const dados = new FormData();
            dados.append('acao', 'enviar');
            dados.append('turma_id', turma);
            dados.append('aluno_id', item.aluno.id);
            dados.append('nome', nome);
            dados.append('visivel_aluno', visivel);
            dados.append('arquivo', item.arquivo, item.arquivo.name);
            try {
                await postar(dados);
                item.estado = 'feito';
                recarregar = true;
            } catch (e) {
                item.estado = 'erro';
                item.aviso = e.message;
            }
            mostrar(item);
        }
        enviando = false;
        atualizarResumo();
    });

    modal.addEventListener('hide.bs.modal', (e) => { if (enviando) e.preventDefault(); });
    modal.addEventListener('hidden.bs.modal', () => {
        if (recarregar) {
            window.location.reload();
            return;
        }
        [...itens].forEach(tirar);
    });
})();
