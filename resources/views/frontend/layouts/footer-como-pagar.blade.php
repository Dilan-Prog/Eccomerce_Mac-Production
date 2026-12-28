{{--
    FOOTER · Cómo pagar
    Formas de pago que acepta el checkout + videotutoriales.
    Los estilos van aquí (no en @push) porque el footer se incluye después de
    que el layout ya imprimió el stack 'styles' en el <head>.
    El video solo se descarga cuando el cliente lo abre.
--}}
<style>
    .fpagar { border-top: 1px solid rgba(255,255,255,.1); padding: 28px 0 32px; }
    .fpagar h4 { color: #fff; font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: 1.5px; margin: 0 0 18px; }
    .fpagar-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) auto; gap: 32px; align-items: start; }
    .fpagar-item strong { display: block; color: #fff; font-size: 14px; font-weight: 700; margin-bottom: 4px; }
    .fpagar-item p { font-size: 13px; line-height: 1.55; color: rgba(255,255,255,.7); margin: 0; }
    .fpagar-logos { display: flex; gap: 8px; margin-bottom: 12px; }
    .fpagar-logos img { width: 56px; height: 34px; padding: 5px 7px; object-fit: contain; background: #fff; border-radius: 5px; }
    .fpagar-videos { display: flex; flex-direction: column; gap: 10px; }
    .fpagar-btn { display: inline-flex; align-items: center; gap: 9px; min-height: 44px; padding: 8px 16px; background: rgba(255,255,255,.08); border: 1px solid rgba(255,255,255,.2); border-radius: 6px; color: #fff; font: inherit; font-size: 13px; font-weight: 600; text-align: left; cursor: pointer; transition: background .2s, border-color .2s; }
    .fpagar-btn:hover { background: rgba(255,255,255,.16); border-color: rgba(255,255,255,.4); }
    .fpagar-btn:focus-visible, .fpagar-cerrar:focus-visible { outline: 2px solid var(--amarillo-destacado, #F6AD1C); outline-offset: 2px; }
    .fpagar-btn svg { flex-shrink: 0; color: var(--amarillo-destacado, #F6AD1C); }
    .fpagar-modal { width: min(920px, calc(100vw - 32px)); max-width: none; margin: auto; padding: 0; border: 0; border-radius: 10px; overflow: hidden; background: #0B1A2E; color: #fff; }
    .fpagar-modal::backdrop { background: rgba(0,20,45,.75); }
    .fpagar-modal-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 8px 8px 8px 18px; font-size: 15px; font-weight: 700; }
    .fpagar-cerrar { width: 44px; height: 44px; background: none; border: 0; color: #fff; font-size: 26px; line-height: 1; cursor: pointer; }
    .fpagar-modal video { display: block; width: 100%; aspect-ratio: 16 / 9; max-height: calc(100vh - 110px); object-fit: contain; background: #0B1A2E; }
    @media (max-width: 960px) {
        .fpagar-grid { grid-template-columns: 1fr 1fr; gap: 24px 28px; }
    }
    @media (max-width: 560px) {
        .fpagar-grid { grid-template-columns: 1fr; gap: 18px; }
    }
</style>

<section class="fpagar" id="como-pagar" aria-labelledby="fpagar-titulo">
    <h4 id="fpagar-titulo">Cómo pagar</h4>
    <div class="fpagar-grid">
        <div class="fpagar-item">
            <div class="fpagar-logos">
                <img src="{{ asset('frontend/images/iconos-empresas/Visa_logo_with_bgc.webp') }}" alt="Visa" loading="lazy">
                <img src="{{ asset('frontend/images/iconos-empresas/mastercard-logo_with_bgc.webp') }}" alt="Mastercard" loading="lazy">
                <img src="{{ asset('frontend/images/iconos-empresas/American-Express-Color_with_bgc.webp') }}" alt="American Express" loading="lazy">
            </div>
            <strong>Tarjeta de crédito o débito</strong>
            <p>Visa, Mastercard y American Express. Pagas aquí mismo, sin cuenta de PayPal.</p>
        </div>
        <div class="fpagar-item">
            <div class="fpagar-logos">
                <img src="{{ asset('frontend/images/iconos-empresas/Paypal-logo_with_bgc.webp') }}" alt="PayPal" loading="lazy">
            </div>
            <strong>PayPal</strong>
            <p>Inicia sesión en tu cuenta de PayPal y confirma el pago.</p>
        </div>
        <div class="fpagar-item">
            <div class="fpagar-logos">
                <img src="{{ asset('frontend/images/iconos-empresas/bank_BBVA-logo_with_bgc.webp') }}" alt="BBVA" loading="lazy">
            </div>
            <strong>Transferencia SPEI</strong>
            <p>Al hacer tu pedido te damos la CLABE. Usa tu número de pedido como referencia.</p>
        </div>
        <div class="fpagar-videos">
            <button type="button" class="fpagar-btn" data-titulo="Cómo comprar"
                    data-video="{{ asset('videos/tutoriales/como-comprar.mp4') }}">
                <svg width="14" height="14" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M3 1.5v13l11-6.5z"/></svg>
                Video: cómo comprar
            </button>
            <button type="button" class="fpagar-btn" data-titulo="Cómo pagar con PayPal"
                    data-video="{{ asset('videos/tutoriales/como-pagar-paypal.mp4') }}">
                <svg width="14" height="14" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M3 1.5v13l11-6.5z"/></svg>
                Video: cómo pagar con PayPal
            </button>
        </div>
    </div>

    <dialog class="fpagar-modal" id="fpagar-modal" aria-labelledby="fpagar-modal-titulo">
        <div class="fpagar-modal-head">
            <span id="fpagar-modal-titulo"></span>
            <button type="button" class="fpagar-cerrar" aria-label="Cerrar video">&times;</button>
        </div>
        <video controls playsinline preload="none"></video>
    </dialog>
</section>

<script>
    (function () {
        var modal = document.getElementById('fpagar-modal');
        var video = modal.querySelector('video');

        document.querySelectorAll('.fpagar-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                document.getElementById('fpagar-modal-titulo').textContent = btn.dataset.titulo;
                video.src = btn.dataset.video;
                modal.showModal();
                video.play().catch(function () {});
            });
        });

        modal.querySelector('.fpagar-cerrar').addEventListener('click', function () { modal.close(); });
        // Clic fuera del video (en el fondo) también cierra.
        modal.addEventListener('click', function (e) { if (e.target === modal) modal.close(); });
        modal.addEventListener('close', function () {
            video.pause();
            video.removeAttribute('src');
            video.load();
        });
    })();
</script>
