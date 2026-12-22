(function () {
    if (!window.L || !L.Map) {
        return;
    }

    var lastTouchAt = 0;
    document.addEventListener('touchstart', function () {
        lastTouchAt = Date.now();
    }, true);

    function isInteractive(target) {
        if (!target || typeof target.closest !== 'function') {
            return false;
        }
        return !!target.closest('.leaflet-control, .leaflet-popup, a, button, input, textarea, select, label');
    }

    function attachMousePan(map) {
        var container = map.getContainer();
        var armed = false;
        var panning = false;
        var startX = 0;
        var startY = 0;
        var lastX = 0;
        var lastY = 0;

        function stopPan() {
            armed = false;
            if (!panning) {
                return;
            }
            panning = false;
            container.classList.remove('leaflet-dragging');
        }

        document.addEventListener('mousedown', function (e) {
            if (e.button !== 0 || e.shiftKey) {
                return;
            }
            if (Date.now() - lastTouchAt < 700) {
                return;
            }
            if (!container.contains(e.target) || isInteractive(e.target)) {
                return;
            }
            armed = true;
            panning = false;
            startX = lastX = e.clientX;
            startY = lastY = e.clientY;
        }, true);

        document.addEventListener('mousemove', function (e) {
            if (!armed) {
                return;
            }
            if (L.Draggable && L.Draggable._dragging) {
                armed = false;
                return;
            }
            if (!panning) {
                if (Math.abs(e.clientX - startX) + Math.abs(e.clientY - startY) < 4) {
                    return;
                }
                panning = true;
                map.closePopup();
                container.classList.add('leaflet-dragging');
            }
            var dx = e.clientX - lastX;
            var dy = e.clientY - lastY;
            lastX = e.clientX;
            lastY = e.clientY;
            if (dx || dy) {
                map.panBy([-dx, -dy], { animate: false });
            }
            if (e.cancelable) {
                e.preventDefault();
            }
        }, true);

        document.addEventListener('mouseup', stopPan, true);
        window.addEventListener('blur', stopPan);
    }

    L.Map.addInitHook(function () {
        attachMousePan(this);
    });
})();
