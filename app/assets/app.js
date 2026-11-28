// Mi tiempo · comportamiento (sin dependencias)
(function () {
  // Confirmación antes de acciones delicadas
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-confirm]');
    if (b && !window.confirm(b.getAttribute('data-confirm'))) {
      e.preventDefault();
    }
  });

  // Solo un menú emergente abierto a la vez; se cierra al pulsar fuera
  document.addEventListener('toggle', function (e) {
    var d = e.target;
    if (d.matches && d.matches('details.pop') && d.open) {
      document.querySelectorAll('details.pop[open]').forEach(function (o) { if (o !== d && !o.contains(d)) o.open = false; });
    }
  }, true);
  document.addEventListener('click', function (e) {
    if (!e.target.closest('details.pop')) {
      document.querySelectorAll('details.pop[open]').forEach(function (o) { o.open = false; });
    }
  });

  // Copiar al portapapeles los bloques de texto
  document.querySelectorAll('pre.copiar').forEach(function (p) {
    p.title = 'Pulsa para copiar';
    p.addEventListener('click', function () {
      if (navigator.clipboard) {
        navigator.clipboard.writeText(p.textContent).then(function () {
          p.classList.add('copiado');
          setTimeout(function () { p.classList.remove('copiado'); }, 1200);
        });
      }
    });
  });

  /* ---------- Diálogo de bloque ---------- */
  var dlg = document.getElementById('dlg-bloque');
  function abrirDialogo(d, nuevo) {
    if (!dlg) return;
    var f = dlg.querySelector('form');
    f.querySelector('[name=id]').value = nuevo ? 0 : d.id;
    f.titulo.value = d.titulo || '';
    f.actividad.value = d.actividad || 'personal';
    f.subtipo.value = d.subtipo || '';
    f.fecha.value = d.fecha || '';
    f.inicio.value = d.inicio || '17:00';
    f.dur.value = d.dur || 60;
    f.notas.value = d.notas || '';
    f.fijado.checked = nuevo ? true : d.fijado === '1';
    if (f.estado) f.estado.value = d.estado || 'pendiente';
    dlg.querySelector('#dlg-tit').textContent = nuevo ? 'Nuevo bloque' : 'Editar bloque';
    dlg.querySelectorAll('.solo-editar').forEach(function (x) { x.hidden = nuevo; });
    if (typeof dlg.showModal === 'function') dlg.showModal(); else dlg.setAttribute('open', '');
    if (nuevo) f.titulo.focus();
  }
  if (dlg) {
    dlg.querySelector('[data-cerrar]').addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
  }
  document.addEventListener('click', function (e) {
    var n = e.target.closest('.nuevo-bloque');
    if (n) { e.preventDefault(); abrirDialogo({ fecha: n.getAttribute('data-fecha') }, true); return; }
    var b = e.target.closest('a.editar-bloque');
    if (b) { e.preventDefault(); abrirDialogo(b.dataset, false); }
  });

  /* ---------- Rejilla semanal: pulsar para editar, arrastrar para mover ---------- */
  var rej = document.querySelector('.rejilla');
  var csrf = document.querySelector('meta[name=csrf]');
  if (rej) {
    var INI = 7 * 60, PASO = 15;
    rej.addEventListener('click', function (e) {
      var b = e.target.closest('.rj-bl.editar-bloque');
      if (b && !b.dataset.movido) abrirDialogo(b.dataset, false);
    });
    var arr = null;
    rej.addEventListener('pointerdown', function (e) {
      var b = e.target.closest('.rj-bl[data-arrastrable]');
      if (!b || e.button !== 0) return;
      arr = { b: b, x: e.clientX, y: e.clientY, top: b.offsetTop, col: b.parentNode, moviendo: false };
      delete b.dataset.movido;
    });
    document.addEventListener('pointermove', function (e) {
      if (!arr) return;
      var dx = e.clientX - arr.x, dy = e.clientY - arr.y;
      if (!arr.moviendo && Math.abs(dx) + Math.abs(dy) < 6) return;
      if (!arr.moviendo) {
        arr.moviendo = true;
        arr.b.classList.add('arrastrando');
        try { arr.b.setPointerCapture(e.pointerId); } catch (x) { /* nada */ }
      }
      e.preventDefault();
      var top = Math.max(0, Math.round((arr.top + dy) / PASO) * PASO);
      var maxTop = arr.col.offsetHeight - arr.b.offsetHeight;
      arr.b.style.top = Math.min(top, maxTop) + 'px';
      var bajo = document.elementsFromPoint(e.clientX, e.clientY).find(function (el) { return el.classList && el.classList.contains('rj-col'); });
      if (bajo && bajo !== arr.b.parentNode) bajo.appendChild(arr.b);
      var m = INI + parseInt(arr.b.style.top, 10);
      arr.b.querySelector('.hh').textContent = String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
    });
    document.addEventListener('pointerup', function () {
      if (!arr) return;
      var a = arr;
      arr = null;
      if (!a.moviendo) return;
      a.b.dataset.movido = '1';
      a.b.classList.remove('arrastrando');
      var m = INI + parseInt(a.b.style.top, 10);
      var fd = new FormData();
      fd.append('_csrf', csrf.content);
      fd.append('a', 'bloque_mover');
      fd.append('id', a.b.dataset.id);
      fd.append('fecha', a.b.parentNode.getAttribute('data-fecha'));
      fd.append('inicio', String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0'));
      fetch('index.php?p=accion', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) { if (!j.ok) alert('No se ha podido mover.'); location.reload(); })
        .catch(function () { location.reload(); });
    });
  }
})();
