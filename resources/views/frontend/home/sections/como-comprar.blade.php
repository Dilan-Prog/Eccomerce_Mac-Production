@push('styles')
<style>
  .como-comprar-section {
    padding: 48px 0 24px;
  }
  .como-comprar-head {
    text-align: center;
    max-width: 640px;
    margin: 0 auto 28px;
  }
  .como-comprar-eyebrow {
    display: inline-block;
    background: var(--azul-claro, #E6EFF8);
    color: var(--azul-principal, #003E7E);
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;
    padding: 6px 14px;
    border-radius: 999px;
    margin-bottom: 12px;
  }
  .como-comprar-head h2 {
    font-size: 28px;
    font-weight: 800;
    color: var(--negro-texto, #1A202C);
    margin-bottom: 10px;
  }
  .como-comprar-head p {
    font-size: 15px;
    color: var(--gris-texto, #4A5568);
    line-height: 1.6;
    margin: 0;
  }
  .como-comprar-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 24px;
  }
  .como-comprar-card {
    background: #fff;
    border: 1px solid #E2E8F0;
    border-radius: 14px;
    overflow: hidden;
    box-shadow: 0 4px 14px rgba(0, 40, 86, 0.06);
    display: flex;
    flex-direction: column;
  }
  .como-comprar-card video {
    display: block;
    width: 100%;
    aspect-ratio: 16 / 9;
    background: #0B1A2E;
    object-fit: contain;
  }
  .como-comprar-card-body {
    padding: 18px 20px 20px;
    display: flex;
    gap: 14px;
    align-items: flex-start;
  }
  .como-comprar-step {
    flex-shrink: 0;
    width: 34px;
    height: 34px;
    border-radius: 50%;
    background: var(--azul-principal, #003E7E);
    color: #fff;
    font-weight: 800;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  .como-comprar-card h3 {
    font-size: 17px;
    font-weight: 700;
    color: var(--negro-texto, #1A202C);
    margin: 0 0 4px;
  }
  .como-comprar-card p {
    font-size: 14px;
    color: var(--gris-texto, #4A5568);
    line-height: 1.55;
    margin: 0;
  }
  .como-comprar-ayuda {
    margin-top: 24px;
    text-align: center;
    font-size: 14px;
    color: var(--gris-texto, #4A5568);
  }
  .como-comprar-ayuda a {
    color: var(--azul-principal, #003E7E);
    font-weight: 700;
  }
  @media (max-width: 767px) {
    .como-comprar-grid { grid-template-columns: 1fr; }
    .como-comprar-head h2 { font-size: 23px; }
  }
</style>
@endpush

<section id="como-comprar" class="como-comprar-section">
  <div class="container">
    <div class="como-comprar-head">
      <span class="como-comprar-eyebrow">Videotutoriales</span>
      <h2>¿Cómo comprar en macdelnorte.com?</h2>
      <p>Te mostramos paso a paso cómo hacer tu pedido y cómo pagarlo en nuestro sitio.</p>
    </div>

    <div class="como-comprar-grid">
      <article class="como-comprar-card">
        <video controls preload="metadata" playsinline
               src="{{ asset('videos/tutoriales/como-comprar.mp4') }}#t=0.5">
          Tu navegador no puede reproducir este video.
        </video>
        <div class="como-comprar-card-body">
          <span class="como-comprar-step">1</span>
          <div>
            <h3>Cómo comprar</h3>
            <p>Busca tus productos, agrégalos al carrito y completa tu pedido.</p>
          </div>
        </div>
      </article>

      <article class="como-comprar-card">
        <video controls preload="metadata" playsinline
               src="{{ asset('videos/tutoriales/como-pagar-paypal.mp4') }}#t=0.5">
          Tu navegador no puede reproducir este video.
        </video>
        <div class="como-comprar-card-body">
          <span class="como-comprar-step">2</span>
          <div>
            <h3>Cómo pagar con PayPal</h3>
            <p>Elige PayPal como forma de pago y termina tu compra de forma segura.</p>
          </div>
        </div>
      </article>
    </div>

    <p class="como-comprar-ayuda">
      ¿Tienes dudas? Escríbenos por
      <a href="{{ config('contact.whatsapp.url') }}" target="_blank" rel="noopener">WhatsApp</a>
      o por <a href="{{ route('contact') }}">correo</a> y te ayudamos a concretar tu compra.
    </p>
  </div>
</section>
