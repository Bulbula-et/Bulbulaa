/**
 * Bulbula Brokers — listing photo gallery and full-screen viewer.
 * Progressive enhancement: without JS the page still renders the first photo.
 */
(function () {
  'use strict';

  const ZOOM_MIN = 1;
  const ZOOM_MAX = 4;
  const ZOOM_STEP = 1.25;

  document.addEventListener('DOMContentLoaded', () => {
    const gallery = document.querySelector('[data-profile-gallery]');
    const lightbox = document.querySelector('[data-gallery-lightbox]');
    if (!gallery) return;

    const mainImg = gallery.querySelector('[data-gallery-main-img]');
    const caption = gallery.querySelector('[data-gallery-caption]');
    const counter = gallery.querySelector('[data-gallery-counter]');
    const thumbButtons = Array.from(gallery.querySelectorAll('.b-gallery__thumb[data-gallery-dot]'));
    const allDotButtons = Array.from(document.querySelectorAll('[data-gallery-dot]'));
    const openButtons = Array.from(document.querySelectorAll('[data-gallery-open]'));
    const prevButtons = Array.from(document.querySelectorAll('[data-gallery-prev], [data-lightbox-prev]'));
    const nextButtons = Array.from(document.querySelectorAll('[data-gallery-next], [data-lightbox-next]'));

    const slides = thumbButtons.map((button) => ({
      src: button.getAttribute('data-gallery-src') || '',
      label: button.getAttribute('data-gallery-label') || '',
    })).filter((slide) => slide.src !== '');
    if (slides.length === 0) return;

    const lightboxImage = lightbox ? lightbox.querySelector('[data-lightbox-image]') : null;
    const lightboxCaption = lightbox ? lightbox.querySelector('[data-lightbox-caption]') : null;
    const lightboxCounter = lightbox ? lightbox.querySelector('[data-lightbox-counter]') : null;
    const viewport = lightbox ? lightbox.querySelector('[data-lightbox-viewport]') : null;
    const closeButtons = lightbox ? Array.from(lightbox.querySelectorAll('[data-gallery-close]')) : [];
    const zoomInButton = lightbox ? lightbox.querySelector('[data-zoom-in]') : null;
    const zoomOutButton = lightbox ? lightbox.querySelector('[data-zoom-out]') : null;
    const zoomResetButton = lightbox ? lightbox.querySelector('[data-zoom-reset]') : null;

    let currentIndex = 0;
    let lastFocused = null;
    let bodyOverflow = '';

    // Zoom/pan state for the lightbox.
    let scale = 1;
    let panX = 0;
    let panY = 0;
    const activePointers = new Map();
    let pinchDistance = 0;
    let pinchCenter = null;
    let swipeStart = null;

    const setTransform = () => {
      if (!lightboxImage || !viewport) return;
      lightboxImage.style.transform = 'translate(' + panX + 'px, ' + panY + 'px) scale(' + scale + ')';
      viewport.classList.toggle('is-zoomed', scale > ZOOM_MIN + 0.01);
      if (zoomResetButton) zoomResetButton.textContent = Math.round(scale * 100) + '%';
    };

    const clampPan = () => {
      if (!viewport) return;
      const maxX = Math.max(0, (viewport.clientWidth * (scale - 1)) / 2);
      const maxY = Math.max(0, (viewport.clientHeight * (scale - 1)) / 2);
      panX = Math.max(-maxX, Math.min(maxX, panX));
      panY = Math.max(-maxY, Math.min(maxY, panY));
    };

    const resetZoom = () => {
      scale = ZOOM_MIN;
      panX = 0;
      panY = 0;
      setTransform();
    };

    const applyZoom = (nextScale, focalPoint) => {
      if (!viewport) return;
      const previous = scale;
      scale = Math.max(ZOOM_MIN, Math.min(ZOOM_MAX, nextScale));
      if (scale === ZOOM_MIN) {
        panX = 0;
        panY = 0;
      } else {
        const rect = viewport.getBoundingClientRect();
        const focal = focalPoint || { x: rect.left + rect.width / 2, y: rect.top + rect.height / 2 };
        const fx = focal.x - (rect.left + rect.width / 2);
        const fy = focal.y - (rect.top + rect.height / 2);
        panX = fx - (fx - panX) * (scale / previous);
        panY = fy - (fy - panY) * (scale / previous);
        clampPan();
      }
      setTransform();
    };

    const zoomIn = (focalPoint) => applyZoom(scale * ZOOM_STEP, focalPoint);
    const zoomOut = (focalPoint) => applyZoom(scale / ZOOM_STEP, focalPoint);

    const preload = (index) => {
      const slide = slides[(index + slides.length) % slides.length];
      if (slide) {
        const image = new Image();
        image.src = slide.src;
      }
    };

    const setSlide = (index) => {
      const normalized = (index + slides.length) % slides.length;
      const slide = slides[normalized];
      currentIndex = normalized;
      if (mainImg) {
        mainImg.src = slide.src;
        mainImg.alt = slide.label || 'Listing photo';
      }
      if (caption) caption.textContent = slide.label || '';
      if (counter) counter.textContent = (normalized + 1) + ' / ' + slides.length;
      if (lightboxImage) {
        lightboxImage.src = slide.src;
        lightboxImage.alt = slide.label || 'Listing photo';
      }
      if (lightboxCaption) lightboxCaption.textContent = slide.label || '';
      if (lightboxCounter) lightboxCounter.textContent = (normalized + 1) + ' / ' + slides.length;
      allDotButtons.forEach((button) => {
        const dotIndex = Number(button.getAttribute('data-gallery-dot'));
        const active = dotIndex === normalized;
        button.classList.toggle('is-active', active);
        button.setAttribute('aria-current', active ? 'true' : 'false');
      });
      resetZoom();
      preload(normalized + 1);
      preload(normalized - 1);
    };

    const step = (offset) => setSlide(currentIndex + offset);

    const isOpen = () => !!(lightbox && !lightbox.hidden);

    const focusableSelector = 'a[href], button:not([disabled]), textarea, input, select, [tabindex]:not([tabindex="-1"])';

    const openLightbox = (index) => {
      if (!lightbox) return;
      lastFocused = document.activeElement;
      bodyOverflow = document.body.style.overflow;
      document.body.style.overflow = 'hidden';
      setSlide(typeof index === 'number' ? index : currentIndex);
      lightbox.hidden = false;
      lightbox.classList.add('is-open');
      const focusTarget = lightbox.querySelector('[data-gallery-close]') || lightbox.querySelector(focusableSelector);
      if (focusTarget) focusTarget.focus();
    };

    const closeLightbox = () => {
      if (!lightbox) return;
      lightbox.classList.remove('is-open');
      lightbox.hidden = true;
      document.body.style.overflow = bodyOverflow;
      resetZoom();
      if (lastFocused && typeof lastFocused.focus === 'function') lastFocused.focus();
    };

    allDotButtons.forEach((button) => {
      button.addEventListener('click', () => {
        const index = Number(button.getAttribute('data-gallery-dot'));
        if (Number.isFinite(index)) setSlide(index);
      });
    });
    openButtons.forEach((button) => button.addEventListener('click', () => openLightbox(currentIndex)));
    prevButtons.forEach((button) => button.addEventListener('click', () => step(-1)));
    nextButtons.forEach((button) => button.addEventListener('click', () => step(1)));
    closeButtons.forEach((button) => button.addEventListener('click', closeLightbox));

    if (lightboxImage) {
      lightboxImage.addEventListener('load', resetZoom);
      lightboxImage.addEventListener('dblclick', (event) => {
        event.preventDefault();
        applyZoom(scale > ZOOM_MIN ? ZOOM_MIN : 2.5, { x: event.clientX, y: event.clientY });
      });
    }
    if (zoomInButton) zoomInButton.addEventListener('click', () => zoomIn(null));
    if (zoomOutButton) zoomOutButton.addEventListener('click', () => zoomOut(null));
    if (zoomResetButton) zoomResetButton.addEventListener('click', resetZoom);

    if (viewport) {
      viewport.addEventListener('wheel', (event) => {
        event.preventDefault();
        const focal = { x: event.clientX, y: event.clientY };
        if (event.deltaY < 0) zoomIn(focal); else zoomOut(focal);
      }, { passive: false });

      viewport.addEventListener('pointerdown', (event) => {
        viewport.setPointerCapture(event.pointerId);
        activePointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        swipeStart = { x: event.clientX, y: event.clientY, time: Date.now() };
        if (activePointers.size === 2) {
          const [a, b] = Array.from(activePointers.values());
          pinchDistance = Math.hypot(a.x - b.x, a.y - b.y);
          pinchCenter = { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
        }
        viewport.classList.add('is-panning');
      });

      viewport.addEventListener('pointermove', (event) => {
        if (!activePointers.has(event.pointerId)) return;
        const previous = activePointers.get(event.pointerId);
        activePointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

        if (activePointers.size === 1 && scale > ZOOM_MIN) {
          panX += event.clientX - previous.x;
          panY += event.clientY - previous.y;
          clampPan();
          setTransform();
          return;
        }

        if (activePointers.size === 2) {
          const [a, b] = Array.from(activePointers.values());
          const distance = Math.hypot(a.x - b.x, a.y - b.y);
          const center = { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
          if (pinchDistance > 0 && pinchCenter) {
            panX += center.x - pinchCenter.x;
            panY += center.y - pinchCenter.y;
            applyZoom(scale * (distance / pinchDistance), center);
            clampPan();
            setTransform();
          }
          pinchDistance = distance;
          pinchCenter = center;
        }
      });

      const endPointer = (event) => {
        const start = swipeStart;
        activePointers.delete(event.pointerId);
        if (activePointers.size < 2) {
          pinchDistance = 0;
          pinchCenter = null;
        }
        if (activePointers.size === 0) {
          viewport.classList.remove('is-panning');
          if (scale === ZOOM_MIN && start) {
            const dx = event.clientX - start.x;
            const dy = event.clientY - start.y;
            const elapsed = Date.now() - start.time;
            if (Math.abs(dx) > 48 && Math.abs(dx) > Math.abs(dy) * 1.35 && elapsed < 800) {
              step(dx < 0 ? 1 : -1);
            }
          }
          swipeStart = null;
        }
      };

      viewport.addEventListener('pointerup', endPointer);
      viewport.addEventListener('pointercancel', endPointer);
      viewport.addEventListener('lostpointercapture', endPointer);
    }

    if (lightbox) {
      document.addEventListener('keydown', (event) => {
        if (!isOpen()) return;
        const tag = (event.target && event.target.tagName) ? event.target.tagName.toLowerCase() : '';
        if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

        if (event.key === 'Escape') { event.preventDefault(); closeLightbox(); }
        else if (event.key === 'ArrowLeft') { event.preventDefault(); step(-1); }
        else if (event.key === 'ArrowRight') { event.preventDefault(); step(1); }
        else if (event.key === 'Home') { event.preventDefault(); setSlide(0); }
        else if (event.key === 'End') { event.preventDefault(); setSlide(slides.length - 1); }
        else if (event.key === '+' || event.key === '=') { event.preventDefault(); zoomIn(null); }
        else if (event.key === '-' || event.key === '_') { event.preventDefault(); zoomOut(null); }
        else if (event.key === '0') { event.preventDefault(); resetZoom(); }
        else if (event.key === 'Tab') {
          const focusables = Array.from(lightbox.querySelectorAll(focusableSelector)).filter((el) => !el.disabled && el.offsetParent !== null);
          if (focusables.length === 0) return;
          const first = focusables[0];
          const last = focusables[focusables.length - 1];
          if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
          } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
          }
        }
      });
    }

    setSlide(0);
  });
})();
