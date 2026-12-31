/**
 * Visor Lightbox perezoso (PhotoSwipe v5) exclusivo para imágenes dentro de `.prose-chipiona`.
 * - 0 KB de descarga inicial: PhotoSwipe y su CSS solo se cargan al primer clic/toque en una imagen.
 * - Soporta pinch-to-zoom táctil en móvil, rueda del ratón, doble clic/toque hasta 4x,
 *   arrastre con inercia, galería con flechas, pie de foto accesible (XSS-safe) y botón de imagen original.
 */

const MIN_ZOOMABLE_DIMENSION = 64;
const IMAGE_URL_PATTERN = /\.(?:webp|avif|png|jpe?g|gif)(?:[?#].*)?$/i;

let pswpModulePromise = null;
let isOpening = false;

/**
 * Carga bajo demanda PhotoSwipe v5 y su hoja de estilos oficial (una sola vez por sesión).
 */
function loadPhotoSwipe() {
    if (!pswpModulePromise) {
        pswpModulePromise = Promise.all([
            import('photoswipe'),
            import('photoswipe/style.css'),
        ])
            .then(([mod]) => mod.default)
            .catch((error) => {
                // No dejar una promesa rechazada en caché si falló la red temporalmente
                pswpModulePromise = null;
                throw error;
            });
    }

    return pswpModulePromise;
}

/**
 * Devuelve etiquetas de interfaz en español o inglés según `<html lang>`.
 */
function getLabels() {
    const lang = (document.documentElement.getAttribute('lang') || 'es').toLowerCase();
    const isEn = lang.startsWith('en');

    return isEn
        ? {
            zoomHint: 'Zoom',
            openAria: 'Enlarge image',
            closeTitle: 'Close (Esc)',
            zoomTitle: 'Zoom in / out',
            arrowPrevTitle: 'Previous image',
            arrowNextTitle: 'Next image',
            openOriginalTitle: 'Open full-size image in a new tab',
            errorMsg: 'The image could not be loaded.',
        }
        : {
            zoomHint: 'Ampliar',
            openAria: 'Ampliar imagen',
            closeTitle: 'Cerrar (Esc)',
            zoomTitle: 'Ampliar / reducir',
            arrowPrevTitle: 'Imagen anterior',
            arrowNextTitle: 'Imagen siguiente',
            openOriginalTitle: 'Abrir imagen original en una nueva pestaña',
            errorMsg: 'No se pudo cargar la imagen.',
        };
}

/**
 * Obtiene la URL efectiva de una imagen del contenido.
 */
function getImageSrc(img) {
    return (img.currentSrc || img.getAttribute('src') || '').trim();
}

/**
 * Extrae el pie de foto seguro desde `<figcaption>` (si existe) o el atributo `alt`.
 */
function getImageCaption(img) {
    const figure = img.closest('figure');
    const figcaption = figure ? figure.querySelector('figcaption') : null;
    if (figcaption && figcaption.textContent.trim() !== '') {
        return figcaption.textContent.trim();
    }

    return (img.getAttribute('alt') || '').trim();
}

/**
 * Determina si una imagen dentro de `.prose-chipiona` debe abrirse en el visor.
 */
function isZoomableImage(img) {
    const src = getImageSrc(img);
    if (!src) {
        return false;
    }

    if (img.closest('[data-no-lightbox]')) {
        return false;
    }

    // Si la imagen está dentro de un enlace a otra página (no a la propia imagen), respetar la navegación del enlace.
    const parentLink = img.closest('a[href]');
    if (parentLink) {
        const href = (parentLink.getAttribute('href') || '').trim();
        if (href && href !== src && !IMAGE_URL_PATTERN.test(href)) {
            return false;
        }
    }

    if (img.complete && img.naturalWidth > 0 && img.naturalHeight > 0) {
        if (Math.max(img.naturalWidth, img.naturalHeight) < MIN_ZOOMABLE_DIMENSION) {
            return false;
        }
    }

    return true;
}

/**
 * Resuelve las dimensiones naturales reales de una imagen (usando el nodo ya cargado o precargándola).
 */
function resolveImageDimensions(img) {
    if (img.complete && img.naturalWidth > 0 && img.naturalHeight > 0) {
        return Promise.resolve({
            w: img.naturalWidth,
            h: img.naturalHeight,
        });
    }

    const src = getImageSrc(img);
    if (!src) {
        return Promise.resolve({ w: 1200, h: 800 });
    }

    return new Promise((resolve) => {
        const probe = new Image();
        let settled = false;

        const finish = (w, h) => {
            if (settled) return;
            settled = true;
            resolve({
                w: w > 0 ? w : 1200,
                h: h > 0 ? h : 800,
            });
        };

        probe.onload = () => finish(probe.naturalWidth, probe.naturalHeight);
        probe.onerror = () => {
            const rect = img.getBoundingClientRect();
            finish(Math.round(rect.width * 2) || 1200, Math.round(rect.height * 2) || 800);
        };
        probe.src = src;

        // Salvaguarda para no bloquear nunca la apertura en conexiones muy lentas
        window.setTimeout(() => {
            const rect = img.getBoundingClientRect();
            finish(Math.round(rect.width * 2) || 1200, Math.round(rect.height * 2) || 800);
        }, 4000);
    });
}

/**
 * Envuelve cada imagen elegible con un contenedor ligero que muestra el indicador discreto «Ampliar»
 * visible también en pantallas táctiles (donde no existe cursor hover).
 */
function decorateZoomableImage(img, labels, onTrigger) {
    if (img.dataset.proseLightboxBound === '1') {
        return;
    }
    img.dataset.proseLightboxBound = '1';

    const caption = getImageCaption(img);
    const ariaText = caption ? `${labels.openAria}: ${caption}` : labels.openAria;

    img.setAttribute('data-prose-zoomable', 'true');

    const parentLink = img.closest('a[href]');
    let trigger;

    if (parentLink) {
        // Evitar anidar role="button" dentro de <a>: reutilizamos el enlace existente como disparador
        trigger = parentLink;
        trigger.classList.add('prose-zoom-trigger');
        trigger.setAttribute('aria-label', ariaText);
        trigger.setAttribute('title', labels.openAria);
    } else {
        trigger = document.createElement('span');
        trigger.className = 'prose-zoom-trigger';
        trigger.setAttribute('role', 'button');
        trigger.setAttribute('tabindex', '0');
        trigger.setAttribute('aria-label', ariaText);
        trigger.setAttribute('title', labels.openAria);

        const parent = img.parentNode;
        if (parent) {
            parent.insertBefore(trigger, img);
            trigger.appendChild(img);
        }
    }

    const badge = document.createElement('span');
    badge.className = 'prose-zoom-badge';
    badge.setAttribute('aria-hidden', 'true');
    badge.innerHTML =
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">' +
        '<circle cx="11" cy="11" r="7"></circle>' +
        '<line x1="21" y1="21" x2="16.65" y2="16.65"></line>' +
        '<line x1="11" y1="8" x2="11" y2="14"></line>' +
        '<line x1="8" y1="11" x2="14" y2="11"></line>' +
        '</svg>';
    const badgeText = document.createElement('span');
    badgeText.textContent = labels.zoomHint;
    badge.appendChild(badgeText);
    trigger.appendChild(badge);

    // Si la imagen aún no había cargado al decorar y resulta ser un icono diminuto (<64px), revertir el envoltorio
    if (!img.complete) {
        img.addEventListener(
            'load',
            () => {
                if (img.naturalWidth > 0 && Math.max(img.naturalWidth, img.naturalHeight) < MIN_ZOOMABLE_DIMENSION) {
                    badge.remove();
                    img.removeAttribute('data-prose-zoomable');
                    delete img.dataset.proseLightboxBound;
                    if (!parentLink && trigger.parentNode) {
                        trigger.parentNode.insertBefore(img, trigger);
                        trigger.remove();
                    } else if (parentLink) {
                        parentLink.classList.remove('prose-zoom-trigger');
                    }
                }
            },
            { once: true }
        );
    }

    const activate = (event) => {
        if (img.dataset.proseLightboxBound !== '1') {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        onTrigger(img, trigger);
    };

    trigger.addEventListener('click', activate);
    if (!parentLink) {
        trigger.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                activate(event);
            }
        });
    }
}

/**
 * Abre PhotoSwipe v5 para la galería de imágenes del cuerpo editorial.
 */
async function openProseLightbox(images, clickedIndex, triggerElement, labels) {
    if (isOpening) {
        return;
    }

    isOpening = true;
    triggerElement?.setAttribute('aria-busy', 'true');

    try {
        const clickedImg = images[clickedIndex];
        const [PhotoSwipe, clickedDims] = await Promise.all([
            loadPhotoSwipe(),
            resolveImageDimensions(clickedImg),
        ]);

        const dataSource = images.map((img, idx) => {
            const src = getImageSrc(img);
            const hasDims = img.complete && img.naturalWidth > 0 && img.naturalHeight > 0;
            const rect = img.getBoundingClientRect();
            const fallbackW = Math.round(rect.width * 2) || 1200;
            const fallbackH = Math.round(rect.height * 2) || 800;

            return {
                src,
                msrc: src,
                alt: img.getAttribute('alt') || '',
                caption: getImageCaption(img),
                w: idx === clickedIndex ? clickedDims.w : (hasDims ? img.naturalWidth : fallbackW),
                h: idx === clickedIndex ? clickedDims.h : (hasDims ? img.naturalHeight : fallbackH),
                needsDimensionProbe: idx !== clickedIndex && !hasDims,
                element: img,
            };
        });

        const pswp = new PhotoSwipe({
            dataSource,
            index: clickedIndex,
            bgOpacity: 0.92,
            showHideAnimationType: 'zoom',
            initialZoomLevel: 'fit',
            secondaryZoomLevel: 2,
            maxZoomLevel: 4,
            wheelToZoom: true,
            pinchToClose: true,
            closeOnVerticalDrag: true,
            paddingFn: (viewportSize) => ({
                top: 24,
                bottom: viewportSize.x < 640 ? 72 : 80,
                left: viewportSize.x < 640 ? 8 : 24,
                right: viewportSize.x < 640 ? 8 : 24,
            }),
            closeTitle: labels.closeTitle,
            zoomTitle: labels.zoomTitle,
            arrowPrevTitle: labels.arrowPrevTitle,
            arrowNextTitle: labels.arrowNextTitle,
            errorMsg: labels.errorMsg,
        });

        // Evitar que tocar/seleccionar texto en el pie de foto cierre el visor
        pswp.addFilter('preventPointerEvent', (prevent, e) => {
            if (e?.target?.closest?.('.pswp__prose-caption')) {
                return false;
            }
            return prevent;
        });

        // Para imágenes lazy-loaded vecinas en el mismo artículo, ajustar dimensiones exactas al completar carga
        pswp.on('loadComplete', ({ content }) => {
            if (!content?.data?.needsDimensionProbe) {
                return;
            }
            const loadedEl = content.element;
            if (loadedEl && loadedEl.naturalWidth > 0 && loadedEl.naturalHeight > 0) {
                content.data.w = loadedEl.naturalWidth;
                content.data.h = loadedEl.naturalHeight;
                content.data.needsDimensionProbe = false;
                if (pswp.isOpen) {
                    pswp.refreshSlideContent(content.index);
                }
            }
        });

        // Barra inferior de pie de foto (XSS-safe usando textContent) y botón de imagen original
        pswp.on('uiRegister', () => {
            pswp.ui.registerElement({
                name: 'open-original',
                ariaLabel: labels.openOriginalTitle,
                order: 9,
                isButton: true,
                tagName: 'a',
                html:
                    '<svg aria-hidden="true" viewBox="0 0 24 24" class="pswp__open-original-icon" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
                    '<path d="M14 3h7v7"></path>' +
                    '<path d="M21 3L10 14"></path>' +
                    '<path d="M5 5v14h14v-5"></path>' +
                    '</svg>',
                onInit: (el, pswpInstance) => {
                    el.setAttribute('target', '_blank');
                    el.setAttribute('rel', 'noopener noreferrer');
                    el.setAttribute('title', labels.openOriginalTitle);

                    const updateHref = () => {
                        const currentSrc = pswpInstance.currSlide?.data?.src || '#';
                        el.setAttribute('href', currentSrc);
                    };

                    pswpInstance.on('change', updateHref);
                    updateHref();
                },
            });

            pswp.ui.registerElement({
                name: 'prose-caption',
                order: 9,
                isButton: false,
                appendTo: 'root',
                html: '',
                onInit: (el, pswpInstance) => {
                    el.className = 'pswp__prose-caption';

                    const updateCaption = () => {
                        const text = pswpInstance.currSlide?.data?.caption || '';
                        el.textContent = text;
                        el.hidden = text === '';
                    };

                    const updateZoomVisibility = () => {
                        const slide = pswpInstance.currSlide;
                        const isZoomedIn =
                            slide &&
                            slide.zoomLevels &&
                            slide.currZoomLevel > slide.zoomLevels.initial * 1.15;
                        el.classList.toggle('is-zoomed', Boolean(isZoomedIn));
                    };

                    pswpInstance.on('change', () => {
                        updateCaption();
                        updateZoomVisibility();
                    });
                    pswpInstance.on('zoomPanUpdate', updateZoomVisibility);
                    updateCaption();
                    updateZoomVisibility();
                },
            });
        });

        pswp.on('destroy', () => {
            if (triggerElement && triggerElement.isConnected) {
                triggerElement.focus({ preventScroll: true });
            }
        });

        pswp.init();
    } catch (error) {
        // Fallback seguro si fallase la carga de red del chunk en un despliegue intermedio
        const fallbackSrc = getImageSrc(images[clickedIndex]);
        if (fallbackSrc) {
            window.open(fallbackSrc, '_blank', 'noopener,noreferrer');
        }
        console.error('Error al iniciar PhotoSwipe:', error);
    } finally {
        isOpening = false;
        triggerElement?.removeAttribute('aria-busy');
    }
}

/**
 * Inicializa el visor exclusivamente en las imágenes dentro de `.prose-chipiona`.
 */
export function initProseLightbox() {
    const rawImages = Array.from(document.querySelectorAll('.prose-chipiona img'));
    if (rawImages.length === 0) {
        return;
    }

    const zoomableImages = rawImages.filter(isZoomableImage);
    if (zoomableImages.length === 0) {
        return;
    }

    const labels = getLabels();

    zoomableImages.forEach((img) => {
        decorateZoomableImage(img, labels, (clickedImg, triggerEl) => {
            // Re-evaluar la galería activa por si algún icono diminuto fue revertido tras cargar
            const activeImages = zoomableImages.filter((item) => item.dataset.proseLightboxBound === '1');
            const activeIndex = activeImages.indexOf(clickedImg);
            if (activeIndex >= 0) {
                openProseLightbox(activeImages, activeIndex, triggerEl, labels);
            }
        });
    });
}
