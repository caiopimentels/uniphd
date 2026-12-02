// Enquadrar imagem: arrastar a foto (mouse ou dedo) para escolher a parte
// que aparece no site, e o controle de zoom. Guarda "x,y,zoom" no campo
// escondido de dentro da caixa (x/y em %, zoom 1 a 3) — o mesmo formato que
// o portal usa em object-position/scale (estiloEnquadramento, portal_site.php).
//
// <div class="enq" data-proporcao="3 / 1">            (ou "texto": a do bloco imagem + texto)
//     <div class="enq-moldura"><img src="..."></div>
//     <input type="hidden" name="..." value="50,50,1">
// </div>
(() => {
    if (!document.getElementById('estilo-enquadrar')) {
        const estilo = document.createElement('style');
        estilo.id = 'estilo-enquadrar';
        estilo.textContent = `
            .enq-moldura { position: relative; overflow: hidden; border-radius: 8px; background: #11181f; cursor: grab; touch-action: none; user-select: none; }
            .enq-moldura.arrastando { cursor: grabbing; }
            .enq-moldura img { width: 100%; height: 100%; object-fit: cover; display: block; pointer-events: none; transition: none; }
            .enq-dica { position: absolute; left: 50%; bottom: 8px; transform: translateX(-50%); background: rgba(0,0,0,.6); color: #fff; font-size: 11px; padding: 3px 9px; border-radius: 999px; white-space: nowrap; pointer-events: none; transition: opacity .2s; }
            .enq-moldura.arrastando .enq-dica { opacity: 0; }
            .enq-controles { display: flex; align-items: center; gap: 8px; margin-top: 6px; font-size: 12px; color: var(--text-muted, #6b7280); }
            .enq-controles input[type=range] { flex: 1; }
            .enq-controles button { border: 0; background: none; color: inherit; padding: 0 4px; font-size: 12px; text-decoration: underline; }`;
        document.head.appendChild(estilo);
    }

    const ler = (valor) => {
        const [x, y, z] = String(valor || '').split(',').map(Number);
        return { x: isFinite(x) ? x : 50, y: isFinite(y) ? y : 50, z: isFinite(z) && z >= 1 ? z : 1 };
    };
    const limitar = (v, min, max) => Math.min(max, Math.max(min, v));

    function ativar(caixa) {
        if (caixa.dataset.ativo) return;
        caixa.dataset.ativo = '1';
        const moldura = caixa.querySelector('.enq-moldura');
        const img = moldura.querySelector('img');
        const campo = caixa.querySelector('input[type=hidden]');
        let e = ler(campo.value);

        moldura.insertAdjacentHTML('beforeend', '<span class="enq-dica"><i class="bi bi-arrows-move"></i> arraste para escolher o que aparece</span>');
        caixa.insertAdjacentHTML('beforeend', `<div class="enq-controles"><i class="bi bi-zoom-out"></i><input type="range" min="1" max="3" step="0.05" title="Zoom"><i class="bi bi-zoom-in"></i><button type="button">centralizar</button></div>`);
        const zoom = caixa.querySelector('.enq-controles input');
        zoom.value = e.z;

        const proporcao = () => {
            if (caixa.dataset.proporcao === 'texto') {
                // Imagem + texto: largura do bloco (~540 px) e altura até 460 px.
                const natural = img.naturalWidth && img.naturalHeight ? img.naturalWidth / img.naturalHeight : 4 / 3;
                return Math.max(natural, 540 / 460) + '';
            }
            return caixa.dataset.proporcao || '3 / 1';
        };
        const desenhar = () => {
            moldura.style.aspectRatio = proporcao();
            img.style.objectPosition = `${e.x}% ${e.y}%`;
            img.style.transformOrigin = `${e.x}% ${e.y}%`;
            img.style.scale = e.z;
        };
        const guardar = () => {
            campo.value = `${Math.round(e.x * 10) / 10},${Math.round(e.y * 10) / 10},${e.z}`;
            campo.dispatchEvent(new Event('input', { bubbles: true }));
            campo.dispatchEvent(new Event('change', { bubbles: true }));
        };
        img.addEventListener('load', desenhar);
        desenhar();

        let inicio = null;
        moldura.addEventListener('pointerdown', (ev) => {
            inicio = { px: ev.clientX, py: ev.clientY, x: e.x, y: e.y };
            try { moldura.setPointerCapture(ev.pointerId); } catch (erro) { /* sem captura: segue pelo movimento normal */ }
            moldura.classList.add('arrastando');
        });
        moldura.addEventListener('pointermove', (ev) => {
            if (!inicio) return;
            const cw = moldura.clientWidth, ch = moldura.clientHeight;
            const nw = img.naturalWidth || cw, nh = img.naturalHeight || ch;
            const escala = Math.max(cw / nw, ch / nh);
            // Quanto a foto passa da moldura em cada direção (com o zoom, sobra mais).
            const sobraX = Math.max(nw * escala - cw, 0) + cw * (e.z - 1);
            const sobraY = Math.max(nh * escala - ch, 0) + ch * (e.z - 1);
            if (sobraX > 1) e.x = limitar(inicio.x - (ev.clientX - inicio.px) / sobraX * 100, 0, 100);
            if (sobraY > 1) e.y = limitar(inicio.y - (ev.clientY - inicio.py) / sobraY * 100, 0, 100);
            desenhar();
        });
        const soltar = () => { if (!inicio) return; inicio = null; moldura.classList.remove('arrastando'); guardar(); };
        moldura.addEventListener('pointerup', soltar);
        moldura.addEventListener('pointercancel', soltar);
        zoom.addEventListener('input', () => { e.z = +zoom.value; desenhar(); });
        zoom.addEventListener('change', guardar);
        caixa.querySelector('.enq-controles button').addEventListener('click', () => { e = { x: 50, y: 50, z: 1 }; zoom.value = 1; desenhar(); guardar(); });
        caixa.redesenhar = desenhar;
    }

    window.ativarEnquadradores = (raiz = document) => raiz.querySelectorAll('.enq').forEach(ativar);
    document.addEventListener('DOMContentLoaded', () => window.ativarEnquadradores());
})();
