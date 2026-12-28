// Просмотры ролика по QR-коду календаря: открыли страницу, нажали «Смотреть», досмотрели. Подключают страницы /v/<код>/.
// Зритель — случайный номер в браузере: ни имени, ни адреса.
(function () {
    var code = (location.pathname.match(/^\/v\/([A-Za-z0-9]+)\//) || [])[1], video = document.querySelector('video');
    if (!code || !video || navigator.webdriver) { return; }
    var visitor = '';
    try { visitor = localStorage.getItem('visitor') || ''; } catch (e) {}
    if (!/^[a-f0-9]{32}$/.test(visitor)) {
        visitor = Array.prototype.map.call(crypto.getRandomValues(new Uint8Array(16)), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
        try { localStorage.setItem('visitor', visitor); } catch (e) {}
    }
    function send(event) {
        var data = new FormData();
        data.append('code', code); data.append('event', event); data.append('visitor', visitor);
        if (!(navigator.sendBeacon && navigator.sendBeacon('/video-view', data))) {
            fetch('/video-view', { method: 'POST', body: data, keepalive: true }).catch(function () {});
        }
    }
    var playing = false;
    send('open');
    // Пауза и продолжение — тот же просмотр; новый — после конца ролика.
    video.addEventListener('play', function () { if (!playing) { playing = true; send('play'); } });
    video.addEventListener('ended', function () { playing = false; send('finish'); });
})();
