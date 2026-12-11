(function () {
    // Validación de ISBN (evita lecturas basura y códigos de precio)
    function isbn13Valido(s) {
        if (!/^97[89]\d{10}$/.test(s)) return false;
        let suma = 0;
        for (let i = 0; i < 12; i++) suma += parseInt(s[i], 10) * (i % 2 === 0 ? 1 : 3);
        return (10 - (suma % 10)) % 10 === parseInt(s[12], 10);
    }

    // Crear el recuadro una sola vez
    let modal, video, aviso, stream = null, activo = false, lector = null, alDetectar = null;

    function crearModal() {
        if (modal) return;
        modal = document.createElement('div');
        modal.className = 'isbn-overlay';
        modal.hidden = true;
        modal.innerHTML = `
            <div class="isbn-caja" role="dialog" aria-modal="true" aria-label="Escanear código de barras">
                <div class="isbn-visor">
                    <video playsinline muted></video>
                    <div class="isbn-guia"></div>
                </div>
                <p class="isbn-aviso">Apunta al código de barras de la contraportada</p>
                <button type="button" class="isbn-cerrar">Cancelar</button>
            </div>`;
        document.body.appendChild(modal);
        video = modal.querySelector('video');
        aviso = modal.querySelector('.isbn-aviso');
        modal.querySelector('.isbn-cerrar').addEventListener('click', cerrar);
        modal.addEventListener('click', e => { if (e.target === modal) cerrar(); });
    }

    function cerrar() {
        activo = false;
        if (lector && lector.reset) { try { lector.reset(); } catch (e) {} }
        lector = null;
        if (stream) { stream.getTracks().forEach(t => t.stop()); stream = null; }
        if (video) video.srcObject = null;
        if (modal) modal.hidden = true;
    }

    function exito(isbn) {
        if (!activo) return;
        const cb = alDetectar;
        cerrar();
        if (navigator.vibrate) navigator.vibrate(80);
        if (cb) cb(isbn);
    }

    function cargarZXing() {
        return new Promise((res, rej) => {
            if (window.ZXing) return res();
            const s = document.createElement('script');
            s.src = 'https://unpkg.com/@zxing/library@0.21.3/umd/index.min.js';
            s.onload = res;
            s.onerror = () => rej(new Error('No se pudo cargar el lector'));
            document.head.appendChild(s);
        });
    }

    async function iniciar() {
        activo = true;
        aviso.textContent = 'Apunta al código de barras de la contraportada';

        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            throw new Error('Tu navegador no permite usar la cámara (se necesita HTTPS).');
        }

        // Opción A: detector nativo (Chrome/Android/Edge)
        if ('BarcodeDetector' in window) {
            try {
                const detector = new BarcodeDetector({ formats: ['ean_13'] });
                stream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: { ideal: 'environment' } }, audio: false
                });
                video.srcObject = stream;
                await video.play();

                const bucle = async () => {
                    if (!activo) return;
                    try {
                        const codigos = await detector.detect(video);
                        for (const c of codigos) {
                            if (isbn13Valido(c.rawValue)) return exito(c.rawValue);
                        }
                    } catch (e) {}
                    requestAnimationFrame(bucle);
                };
                bucle();
                return;
            } catch (e) {
                if (e.name === 'NotAllowedError') throw e;
                // si falla otra cosa, probamos con ZXing
            }
        }

        // Opción B: ZXing (iPhone/Safari, Firefox...)
        await cargarZXing();
        lector = new ZXing.BrowserMultiFormatReader();
        await lector.decodeFromConstraints(
            { video: { facingMode: { ideal: 'environment' } }, audio: false },
            video,
            (resultado) => {
                if (resultado && isbn13Valido(resultado.getText())) exito(resultado.getText());
            }
        );
        stream = video.srcObject;
    }

    async function abrir(callback) {
        crearModal();
        alDetectar = callback;
        modal.hidden = false;
        try {
            await iniciar();
        } catch (err) {
            let msg = err.message || 'No se pudo abrir la cámara.';
            if (err.name === 'NotAllowedError') msg = 'Has bloqueado el permiso de cámara. Actívalo en los ajustes del navegador.';
            if (err.name === 'NotFoundError') msg = 'No se ha encontrado ninguna cámara.';
            aviso.textContent = msg;
            activo = false;
        }
    }

    // Conectar todos los botones .js-scan-isbn con el buscador de su formulario
    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.js-scan-isbn');
        if (!btn) return;
        const form = btn.closest('form');
        const input = form && form.querySelector('input[name="q"]');
        if (!input) return;
        abrir(function (isbn) {
            input.value = isbn;
            form.submit();
        });
    });
})();