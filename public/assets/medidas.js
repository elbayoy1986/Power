/* Renglones "cómo se compra" en Ingredientes y Productos: agregar, quitar y cambiar de medida. */
(() => {
  const zona = document.getElementById('pres');
  if (!zona) return;
  const U = window.UNIDADES;
  let n = zona.children.length + 100;
  const opciones = (base, sel) => Object.keys(U).filter((u) => U[u][0] === base).map((u) => `<option${u === sel ? ' selected' : ''}>${u}</option>`).join('');
  const ver = () => zona.dataset.ver;

  function agregar() {
    const d = document.createElement('div');
    d.className = 'pres';
    const i = n++;
    d.innerHTML = `<input name="presentaciones[${i}][nombre]" maxlength="40" placeholder="Caja 24" aria-label="Nombre de la presentación">
      <input name="presentaciones[${i}][trae]" inputmode="decimal" placeholder="24" aria-label="Cuánto trae">
      <select name="presentaciones[${i}][unidad]" aria-label="Unidad">${opciones(U[ver()][0], ver())}</select>
      <button type="button" class="btn texto quitar" aria-label="Quitar presentación">✕</button>`;
    zona.append(d);
    return d;
  }
  document.getElementById('mas-pres').addEventListener('click', () => agregar().querySelector('input').focus());
  zona.addEventListener('click', (e) => { if (e.target.closest('.quitar')) e.target.closest('.pres').remove(); });

  // Solo en Ingredientes: peso, líquido o unidades
  const medida = document.getElementById('ing-medida'), mostrar = document.getElementById('ing-ver');
  if (!medida) return;
  const cambiarVer = () => { zona.dataset.ver = mostrar.value; document.querySelectorAll('[data-ver-texto]').forEach((x) => { x.textContent = mostrar.value; }); };
  medida.addEventListener('change', () => {
    mostrar.innerHTML = opciones(medida.value, '');
    zona.querySelectorAll('select').forEach((s) => { s.innerHTML = mostrar.innerHTML; });
    cambiarVer();
  });
  mostrar.addEventListener('change', cambiarVer);

  // Lo que se prepara aquí no se compra: en vez de presentaciones lleva receta
  const tipos = document.querySelectorAll('[name=tipo]');
  const ajustar = () => {
    const prep = document.querySelector('[name=tipo]:checked').value === 'PREPARACION';
    document.querySelectorAll('[data-solo-compra]').forEach((x) => { x.hidden = prep; });
    document.querySelector('#ing-ok span').textContent = prep ? 'Guardar y armar receta' : 'Guardar ingrediente';
  };
  tipos.forEach((t) => t.addEventListener('change', ajustar));
  ajustar();
})();
