if (
  'serviceWorker' in navigator &&
  (window.location.protocol === 'https:' ||
    window.location.hostname === 'localhost' ||
    window.location.hostname === '127.0.0.1')
) {
  window.addEventListener('load', function () {
    navigator.serviceWorker
      .register('/sw.js', { scope: '/' })
      .then(function (registration) {
        registration.onupdatefound = function () {
          var installingWorker = registration.installing;
          if (installingWorker) {
            installingWorker.onstatechange = function () {
              if (installingWorker.state === 'installed' && navigator.serviceWorker.controller) {
                console.log('[PWA] Nueva versión disponible. Recarga para actualizar.');
              }
            };
          }
        };
      })
      .catch(function (err) {
        console.warn('[PWA] Error al registrar Service Worker:', err);
      });
  });
}
