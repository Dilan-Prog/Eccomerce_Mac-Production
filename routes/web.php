<?php

use App\Http\Controllers\Backend\AdminController;
use App\Http\Controllers\Backend\ProductController;
use App\Http\Controllers\Backend\TrackConversionController;
use App\Http\Controllers\Frontend\FlashSaleController;
use App\Http\Controllers\Frontend\FolletoController;
use App\Http\Controllers\Frontend\BrandsMarkController;
use App\Http\Controllers\Frontend\CartController;
use App\Http\Controllers\Frontend\FrontendProductController;
use App\Http\Controllers\Frontend\HomeController;
use App\Http\Controllers\Frontend\UserAddressController;
use App\Http\Controllers\Frontend\UserDashboardController;
use App\Http\Controllers\Frontend\UserProfileController;
use App\Http\Controllers\Frontend\CheckOutController;
use App\Http\Controllers\Frontend\PaymentController;
use App\Http\Controllers\Frontend\ReviewController;
use App\Http\Controllers\Frontend\UserOrderController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\UploadsServeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Artisan;
use App\Http\Controllers\Backend\ReCaptchaController;
/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', [HomeController::class, 'index'])->name('index');
Route::get('price', [HomeController::class, 'price'])->name('price');
Route::get('contact', [HomeController::class, 'contact'])->name('contact');
Route::get('about', [HomeController::class, 'about'])->name('about');
Route::get('empleos', [HomeController::class, 'empleos'])->name('empleos');
Route::get('associate',[HomeController::class, 'associatePage'])->name('associate');
Route::get('calibracion-puesta', [HomeController::class, 'servicesCalibration'])->name('calibracion-puesta');
Route::get('sistemas', [HomeController::class, 'servicesSistemas'])->name('sistemas');
Route::get('servicio-instalacion-configuracion', [HomeController::class, 'servicesInstalacionConfiguracion'])->name('servicio-instalacion-configuracion');
Route::get('servicio-reparacion-equipos', [HomeController::class, 'servicesReparacionEquipos'])->name('servicio-reparacion-equipos');
Route::get('servicio-calibraciones', [HomeController::class, 'servicesCalibraciones'])->name('servicio-calibraciones');
Route::get('servicio-controladores-temperatura', [HomeController::class, 'servicesControllerTemperature'])->name('servicio-controladores-temperatura');
Route::get('servicio-instalacion-videoregistradores', [HomeController::class, 'servicesVideorecorders'])->name('servicio-instalacion-videoregistradores');
Route::get('servicio-instalacion-medidoresdeflujo', [HomeController::class, 'servicesMedidor'])->name('servicio-instalacion-medidoresdeflujo');
Route::get('servicio-instalacion-plc', [HomeController::class, 'servicesPlc'])->name('servicio-instalacion-plc');
Route::get('servicio-reparacion-videoregistradores', [HomeController::class, 'servicesReparacionvideorecorders'])->name('servicio-reparacion-videoregistradores');
Route::get('paypal-msi-info', [HomeController::class, 'paypalInfo'])->name('paypal-msi-info');
Route::get('servicio-calibracion-ema', [HomeController::class, 'servicesCalibrationEMA'])->name('servicio-calibracion-ema');
Route::get('servicio-calibracion-quemadores', [HomeController::class, 'servicesCalibrationQuemadores'])->name('servicio-calibracion-quemadores');
Route::get('medicion', [HomeController::class, 'servicesMedicion'])->name('medicion');
Route::get('catalogo-productos', [HomeController::class, 'catalogo'])->name('catalogo');
Route::get('categorias', [HomeController::class, 'categorias'])->name('categorias');
Route::get('categorias/{categoria}', [HomeController::class, 'categoriaProductos'])->name('categorias.productos');
// Folletos: Catálogo General a doble página (lector + PDF). Rutas nuevas; no cambian ninguna existente.
Route::get('folletos', [FolletoController::class, 'index'])->name('folletos');
Route::get('folletos/pdf', [FolletoController::class, 'pdf'])->name('folletos.pdf');
Route::get('folletos/fuente.js', [FolletoController::class, 'fuente'])->name('folletos.fuente');

Route::get('Terminos-Condiciones', [HomeController::class, 'terminosCondiciones'])->name('Terminos-Condiciones');
Route::get('Aviso-Legal', [HomeController::class, 'avisoLegal'])->name('Aviso-Legal');
Route::get('Aviso-Privacidad', [HomeController::class, 'avisoPrivacidad'])->name('Aviso-Privacidad');
Route::get('distribuidor-oficial-honeywell', [HomeController::class, 'distribuidorHoneywell'])->name('distribuidor-oficial-honeywell');
// Landings para Brasil (pt-BR). Prefijo /br/ para que queden aisladas del catalogo posicionado.
Route::get('br/honeywell-dc1040', [HomeController::class, 'brHoneywellDc1040'])->name('br.honeywell-dc1040');
Route::get('br/honeywell-dc1010', [HomeController::class, 'brHoneywellDc1010'])->name('br.honeywell-dc1010');
Route::get('br/honeywell-dc1200', [HomeController::class, 'brHoneywellDc1200'])->name('br.honeywell-dc1200');
Route::get('br/honeywell-dc2800', [HomeController::class, 'brHoneywellDc2800'])->name('br.honeywell-dc2800');
Route::get('br/mcdonnell-miller', [HomeController::class, 'brMcdonnellMiller'])->name('br.mcdonnell-miller');
// Una landing por producto McDonnell & Miller. El contenido vive en
// resources/data/br/mcdonnell/{slug}.php; el slug de la URL es el de ese archivo.
Route::get('br/mcdonnell-miller/{slug}', [HomeController::class, 'brMcdonnellProduto'])->name('br.mcdonnell-miller.produto');
Route::get('/googgle-feed_macdelnorte$product-merchant-center',[ProductController::class, 'generateFeedProduct']);
Route::get('/googgle-feed_macdelnorte-facebook',[ProductController::class, 'generateFeedProductFacebook']);

Route::post('/recaptcha-validar', [ReCaptchaController::class, 'verify']);
// Endpoint publico de analitica: sin sesion, sin CSRF y sin errores de sesion compartidos (asi las
// paginas en cache siguen registrando y no se crea una sesion por evento). Limites: ver
// RouteServiceProvider (tracking-ip 300/min por IP, tracking-session 60/min por session_id).
// tracking.origin: solo guarda eventos con Origin/Referer del propio sitio (204 si no); ver VerifyTrackingOrigin.
Route::post('/track-conversion', [TrackConversionController::class, 'store'])
    ->withoutMiddleware([
        \App\Http\Middleware\VerifyCsrfToken::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    ])
    ->middleware(['tracking.origin', 'throttle:tracking-ip', 'throttle:tracking-session'])
    ->name('track.conversion');

// Formularios publicos (asociados, calibracion y puesta en marcha, medicion, cotizacion): guarda en web_leads y avisa. CSRF activo (@csrf en los formularios).
Route::post('solicitudes-web', [\App\Http\Controllers\Frontend\WebLeadController::class, 'store'])->name('web-leads.store')->middleware('throttle:web-leads');

// Sirve /uploads/{path} desde UploadPath::base() cuando el archivo ya no
// existe físicamente en public/uploads (ver app/Support/UploadPath.php).
// Debe quedar fuera de cualquier grupo con middleware de auth: son los
// mismos assets públicos que antes servía Apache directamente.
Route::get('/uploads/{path}', [UploadsServeController::class, 'show'])
    ->where('path', '.*')
    ->name('uploads.show');


// Rutas deshabilitadas por seguridad el 2026-10-08; ver DIAGNOSTICO_INTEGRACION.md

// DESHABILITADA el 2026-10-08 por seguridad: era pública, sin autenticación ni throttle y
// ejecutaba el comando desde el navegador.
// Equivalente por terminal: php artisan products:discount-dc1200 [--dry-run]
// (a pesar del nombre, copia aspel_products.exist a products.qty_aspel; no aplica ningún descuento).
// Para reactivar: quita el comentario.
/*
Route::get('/aplicar-descuento-dc1200', function () {
    Artisan::call('products:discount-dc1200');
    return 'Descuento aplicado!';
});
*/

// DESHABILITADA el 2026-10-08 por seguridad: era pública, sin autenticación ni throttle y
// ejecutaba el comando desde el navegador.
// Equivalente por terminal: php artisan images:convert-png
// (reescribe las rutas de imágenes del slider en la BD; probablemente un one-off obsoleto).
// Para reactivar: quita el comentario.
/*
Route::get('/run-slider-conversion', function () {
    Artisan::call('images:convert-png');

    return response()->json([
        'status' => 'ok',
        'message' => 'Comando ejecutado correctamente',
        'output' => Artisan::output()
    ]);
});
*/

// DESHABILITADA el 2026-10-08 por seguridad: era pública, sin autenticación ni throttle y
// ejecutaba el comando desde el navegador.
// Equivalente por terminal: php artisan images:convert-png
// (reescribe las rutas de imágenes del slider en la BD; probablemente un one-off obsoleto).
// Para reactivar: quita el comentario.
/*
Route::get('/ejecutar-convert', function () {
    Artisan::call('images:convert-png');
    return response()->json(['status' => 'ok', 'message' => 'Comando ejecutado correctamente.']);
});
*/



Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});


require __DIR__.'/auth.php';
Route::get('flash-sale', [FlashSaleController::class, 'index'])->name('flash-sale');

// ── COTIZACIONES FORMALES ────────────────────────────────────────────────────
use App\Http\Controllers\Frontend\CotizacionController;

Route::middleware(['auth'])->prefix('cotizacion')->as('cotizacion.')->group(function () {
    Route::get('formulario',            [CotizacionController::class, 'formulario'])->name('formulario');
    Route::post('formulario',           [CotizacionController::class, 'store'])->name('store');
    Route::post('confirmar',            [CotizacionController::class, 'confirmar'])->name('confirmar');
    Route::get('generada/{cotizacion}', [CotizacionController::class, 'generada'])->name('generada');
    Route::get('pdf/{cotizacion}',      [CotizacionController::class, 'pdf'])->name('pdf');
});

/**Products details */
Route::controller(FrontendProductController::class)->group(function () {
    Route::get('products', 'productsIndex')->name('products.index');
    Route::get('product-detail/{slug}', 'showProduct')->name('product-detail');
    Route::get('change-product-list-view', 'chageListView')->name('change-product-list-view');
});

// Route::get('products', [FrontendProductController::class, 'productsIndex'])->name('products.index');
// Route::get('product-detail/{slug}', [FrontendProductController::class, 'showProduct'])->name('product-detail');
// Route::get('change-product-list-view', [FrontendProductController::class, 'chageListView'])->name('change-product-list-view');
// ── Rutas de carrito PÚBLICAS (lectura: contador e items del sidebar) ──────
Route::get('cart-count',    [CartController::class, 'getCartCount'])->name('cart-count');
Route::get('cart-products', [CartController::class, 'getCartProducts'])->name('cart-products');
Route::get('cart/sidebar-product-total', [CartController::class, 'cartTotal'])->name('cart.sidebar-product-total');

// ── Rutas de carrito PROTEGIDAS (requieren autenticación) ─────────────────
Route::middleware('auth.cart')->group(function () {
    Route::post('add-to-cart',                [CartController::class, 'addToCart'])->name('add-to-cart');
    Route::get('cart-details',                [CartController::class, 'cartDetails'])->name('cart-details');
    Route::post('cart/update-quantity',       [CartController::class, 'updateProductQty'])->name('cart.update-quantity');
    Route::get('clear.cart',                  [CartController::class, 'clearCart'])->name('clear.cart');
    Route::get('cart/remove-product/{rowId}', [CartController::class, 'removeProduct'])->name('cart.remove-product');
    Route::post('cart/remove-sidebar-product',[CartController::class, 'removeSidebarProduct'])->name('cart.remove-sidebar-product');
    Route::post('apply-coupon',                [CartController::class, 'applyCoupon'])->name('apply-coupon');
    Route::post('coupon-calculation',          [CartController::class, 'couponCalculation'])->name('coupon-calculation');
});




Route::group(['middleware' => ['auth','verified','role:user'], 'prefix' => 'user', 'as' => 'user.'],function(){
    Route::get('dashboard', [UserDashboardController::class, 'index'])->name('dashboard');

    Route::get('profile', [UserProfileController::class,'index'])->name('profile');//Perfil de Usuario
    Route::put('profile',[UserProfileController::class,'updateProfile'])->name('profile.update');//Update user
    Route::post('profile',[UserProfileController::class,'updatePassword'])->name('profile.update.password');//Update password
    Route::post('profile/b2b',[UserProfileController::class,'updateB2bInfo'])->name('profile.b2b.update');//Update B2B info
    Route::get('profile/csf/view',[UserProfileController::class,'viewCsf'])->name('profile.csf.view');//View own CSF
    /**User Address */
    // Solo store/update/destroy: el listado y el formulario de alta/edición
    // ahora viven dentro de /user/profile?tab=addresses (modal AJAX), la
    // vista de página completa (index/create/edit) quedó retirada.
    Route::resource('address', UserAddressController::class)->only(['store', 'update', 'destroy']);

    /**User Order */
    // El listado ahora vive en /user/profile?tab=orders (tabla server-side
    // paginada); solo el detalle de una orden sigue en su propia página.
    Route::get('orders/show/{id}', [UserOrderController::class, 'show'])->name('orders.show');


     /**Product Reviews routes */
     Route::post('review', [ReviewController::class, 'create'])->name('review.create');



    /**Checkout route */
    Route::get('checkout',[CheckOutController::class, 'index'])->name('checkout');
    Route::post('checkout/address',[CheckOutController::class, 'createAddress'])->name('checkout.address.create');
    Route::post('checkout/form-submit',[CheckOutController::class, 'checkOutFormSumit'])->name('checkout.form-submit');
    /**Payment routes */
    Route::get('payment',[PaymentController::class, 'index'])->name('payment');
    Route::get('payment-success',[PaymentController::class, 'paymentSuccess'])->name('payment.success')->middleware('signed');
    Route::get('payment-transfer-success', [PaymentController::class, 'paymentTransferSuccess'])
    ->name('payment-transfer.success')
    ->middleware('signed');

    /**Paypal route */
    Route::get('paypal/payment',[PaymentController::class, 'paywithPaypal'])->name('paypal.payment');
    Route::get('paypal/success',[PaymentController::class, 'paypalSuccess'])->name('paypal.success');
    Route::get('paypal/cancel',[PaymentController::class, 'paypalCancel'])->name('paypal.cancel');

    // Endpoint to Paypal

    Route::post('paypal/create-order', [PaymentController::class, 'createOrder'])->name('paypal.createOrder');
    Route::post('paypal/capture-order', [PaymentController::class, 'captureOrder'])->name('paypal.captureOrder');

    /**stripe routes */
    Route::post('stripe/payment', [PaymentController::class, 'payWithStripe'])->name('stripe.payment');

    /**transfer route */
    Route::post('/payment/transfer', [PaymentController::class, 'payWithTransfer'])->name('payment.transfer');



});

/**brand-mark  */
// Route::get('brands-mark', [BrandsMarkController::class , 'index'])->name('brands-mark');

// ⚠️ RUTA TEMPORAL — eliminar después de ejecutar en producción
// DESHABILITADA el 2026-10-08 por seguridad: era pública, sin autenticación ni throttle y
// ejecutaba el comando desde el navegador. El deploy ya lo corre (.cpanel.yml).
// Equivalente por terminal: php artisan storage:link
// Para reactivar: quita el comentario.
/*
Route::get('/run-storage-link', function () {
    try {
        Artisan::call('storage:link');
        return response('<h2 style="color:green">✅ storage:link ejecutado correctamente.</h2><p>Elimina esta ruta de web.php después de usarla.</p>');
    } catch (\Exception $e) {
        return response('<h2 style="color:red">❌ Error: ' . $e->getMessage() . '</h2>');
    }
});
*/

// ⚠️ RUTA TEMPORAL, SIN AUTENTICACIÓN — sobrescribe imágenes reales del catálogo. Eliminar después de usarla.
// Solo procesa los SKUs listados en skus-sin-marca.txt (raíz del proyecto), no todo el catálogo.
// Agrega ?dry=1 a la URL para probar sin escribir nada primero.
// DESHABILITADA el 2026-10-08 por seguridad: era pública, sin autenticación ni throttle y
// ejecutaba el comando desde el navegador (sobrescribe imágenes del catálogo en sitio).
// Equivalente por terminal: php artisan product-images:watermark --sku-file=skus-sin-marca.txt [--dry-run]
// Para reactivar: quita el comentario.
/*
Route::get('/waterimage', function () {
    try {
        $options = ['--sku-file' => base_path('skus-sin-marca.txt')];
        if (request()->boolean('dry')) {
            $options['--dry-run'] = true;
        }
        Artisan::call('product-images:watermark', $options);
        $output = nl2br(e(Artisan::output()));
        return response("<h2 style=\"color:green\">✅ Comando ejecutado.</h2><pre>{$output}</pre><p>Elimina esta ruta de web.php después de usarla.</p>");
    } catch (\Exception $e) {
        return response('<h2 style="color:red">❌ Error: ' . $e->getMessage() . '</h2>');
    }
});
*/
