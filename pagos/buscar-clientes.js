(() => {
  const buscador = document.getElementById('buscarClienteRemoto');
  const estado = document.getElementById('estadoBusquedaCliente');
  const resultados = document.getElementById('resultadosClienteRemoto');
  const campoCliente = document.getElementById('id_cliente');
  const campoServicio = document.getElementById('id_servicio');
  const campoReferenciaUbb = document.getElementById('referencia_ubb');
  const campoMonto = document.getElementById('monto');

  const clienteVacio = document.getElementById('clienteVacio');
  const clienteSeleccionado = document.getElementById('clienteSeleccionado');
  const cambiarCliente = document.getElementById('cambiarCliente');

  if (!buscador || !estado || !resultados || !campoCliente || !campoServicio || !campoReferenciaUbb) return;

  let temporizador;
  let solicitud = 0;
  let serviciosCliente = null;
  let solicitudReferencia = 0;
  let referenciaBaseActual = '';

  function limpiarReferenciaUbb() {
    solicitudReferencia++;
    referenciaBaseActual = '';
    campoReferenciaUbb.value = '';
  }

  const contenedorObligaciones = document.getElementById('contenedorObligaciones');
  const campoObligacion = document.getElementById('id_obligacion');
  const estadoObligaciones = document.getElementById('estadoObligaciones');
  let solicitudObligaciones = 0;

  /* ---------- Abonar adeudos ---------- */
  const campoAbonar = document.getElementById('abonar_adeudos');
  const bloqueAbonar = document.getElementById('bloqueAbonar');
  const botonAbonar = document.getElementById('botonAbonarAdeudos');
  const avisoAbonar = document.getElementById('avisoAbonar');
  const repartoAbono = document.getElementById('repartoAbono');
  const avisoAdelantado = document.getElementById('avisoAdelantado');
  const textoAvisoAbonar = avisoAbonar ? avisoAbonar.textContent : '';
  // Si se llegó desde Adeudos con ?abonar=1, se activa al cargar las mensualidades.
  let abonarAlCargar = false;

  const dineroMx = valor => Number(valor).toLocaleString('es-MX', {
    style: 'currency',
    currency: 'MXN'
  });

  const metodoActual = () =>
    document.querySelector('input[name="metodo_pago"]:checked')?.value || 'EFECTIVO';

  // Igual que el servidor: solo efectivo y tarjeta (las transferencias se confirman mes por mes).
  const metodoPermiteAbono = () => ['EFECTIVO', 'TARJETA'].includes(metodoActual());

  const abonoActivo = () => campoAbonar?.value === '1';

  /*
   * Reparto del monto en las mensualidades pendientes, en el orden de la lista
   * (de la más antigua a la más nueva). Lo usa también la ventana de confirmación.
   */
  function repartirAbono(monto) {
    let centavos = Math.round(Number(monto) * 100);
    if (!Number.isFinite(centavos) || centavos < 0) centavos = 0;

    const meses = [];
    let restante = 0;

    [...(campoObligacion?.options || [])].forEach(opcion => {
      if (!opcion.value) return;
      const saldo = Math.round(Number(opcion.dataset.saldo) * 100);
      if (!Number.isFinite(saldo) || saldo <= 0) return;

      const abono = Math.min(centavos, saldo);
      centavos -= abono;
      restante += saldo - abono;

      meses.push({
        concepto: opcion.dataset.concepto || 'Mensualidad',
        periodo: opcion.dataset.periodo || 'Sin periodo',
        saldo: saldo / 100,
        abono: abono / 100,
        liquida: abono === saldo
      });
    });

    return {
      meses,
      saldoFavor: centavos / 100,
      adeudoRestante: restante / 100,
      adeudoTotal: meses.reduce((suma, m) => suma + m.saldo, 0)
    };
  }

  window.ubbRepartoAbono = () =>
    abonoActivo() ? repartirAbono(campoMonto?.value || 0) : null;

  function pintarReparto() {
    if (!repartoAbono) return;
    repartoAbono.replaceChildren();

    if (!abonoActivo()) {
      repartoAbono.hidden = true;
      return;
    }

    const reparto = repartirAbono(campoMonto?.value || 0);
    const lista = document.createElement('ul');

    reparto.meses.forEach(m => {
      const renglon = document.createElement('li');
      renglon.className = m.abono <= 0 ? 'sin-abono' : (m.liquida ? 'liquida' : 'parcial');
      renglon.append(
        elemento('span', '', m.concepto + ' · ' + m.periodo),
        elemento('strong', '', m.abono <= 0
          ? 'Sin abono (debe ' + dineroMx(m.saldo) + ')'
          : dineroMx(m.abono) + (m.liquida ? ' · queda pagada' : ' de ' + dineroMx(m.saldo)))
      );
      lista.appendChild(renglon);
    });

    repartoAbono.append(
      elemento('strong', 'registro-ui__reparto-titulo',
        'Así se repartirá el pago (adeudo total ' + dineroMx(reparto.adeudoTotal) + ')'),
      lista
    );

    if (reparto.saldoFavor > 0) {
      repartoAbono.appendChild(elemento('p', 'registro-ui__reparto-favor',
        'Saldo a favor: ' + dineroMx(reparto.saldoFavor) + ' (se abona solo a su siguiente mensualidad)'));
    }
    if (reparto.adeudoRestante > 0) {
      repartoAbono.appendChild(elemento('p', 'registro-ui__reparto-restante',
        'Seguirá debiendo: ' + dineroMx(reparto.adeudoRestante)));
    }

    repartoAbono.hidden = false;
  }

  function desactivarAbono() {
    if (!campoAbonar) return;
    campoAbonar.value = '';
    if (campoObligacion) campoObligacion.disabled = false;
    if (botonAbonar) {
      botonAbonar.textContent = 'Abonar adeudos';
      botonAbonar.classList.remove('activo');
    }
    pintarReparto();
  }

  function activarAbono() {
    if (!campoAbonar || !campoObligacion || !metodoPermiteAbono()) return;

    campoAbonar.value = '1';
    campoObligacion.value = '';
    campoObligacion.disabled = true;
    campoReferenciaUbb.value = referenciaBaseActual;

    // Por omisión, el total que debe; se puede cambiar por lo que el cliente entregue.
    const total = repartirAbono(0).adeudoTotal;
    if (campoMonto) campoMonto.value = total > 0 ? total.toFixed(2) : '';

    if (botonAbonar) {
      botonAbonar.textContent = 'Quitar abono y elegir una sola mensualidad';
      botonAbonar.classList.add('activo');
    }
    pintarReparto();
    campoMonto?.focus();
  }

  function revisarMetodoAbono() {
    if (!botonAbonar) return;
    const permite = metodoPermiteAbono();
    botonAbonar.disabled = !permite;
    if (avisoAbonar) {
      avisoAbonar.textContent = permite
        ? textoAvisoAbonar
        : 'Con transferencia o depósito se registra mes por mes: el banco confirma una referencia por mensualidad.';
    }
    if (!permite && abonoActivo()) desactivarAbono();
  }

  botonAbonar?.addEventListener('click', () => {
    if (abonoActivo()) {
      desactivarAbono();
      if (campoMonto) campoMonto.value = '';
    } else {
      activarAbono();
    }
  });

  campoMonto?.addEventListener('input', () => {
    if (abonoActivo()) pintarReparto();
  });

  document.querySelectorAll('input[name="metodo_pago"]').forEach(radio =>
    radio.addEventListener('change', revisarMetodoAbono)
  );

  /* ---------- Recuadro "Adeudos" (columna derecha) ---------- */
  const adeudosVacio = document.getElementById('adeudosVacio');
  const adeudosLista = document.getElementById('adeudosLista');
  const adeudosTotal = document.getElementById('adeudosTotal');
  const adeudosTotalMonto = document.getElementById('adeudosTotalMonto');

  // "2026-12-05" → "05/12/2026"
  const fechaCorta = texto => {
    const partes = String(texto || '').slice(0, 10).split('-');
    return partes.length === 3 ? partes[2] + '/' + partes[1] + '/' + partes[0] : '';
  };

  /*
   * lista = mensualidades pendientes del servicio (o null para el mensaje inicial);
   * mensaje = texto cuando no hay lista (consultando, sin adeudos, error).
   */
  function pintarAdeudos(lista, mensaje) {
    if (!adeudosVacio || !adeudosLista || !adeudosTotal) return;

    adeudosLista.replaceChildren();

    if (!lista || lista.length === 0) {
      adeudosVacio.textContent = mensaje || 'Elige un cliente y su servicio para ver lo que debe.';
      adeudosVacio.classList.toggle('al-corriente', Array.isArray(lista));
      adeudosVacio.hidden = false;
      adeudosLista.hidden = true;
      adeudosTotal.hidden = true;
      return;
    }

    const hoy = new Date().toISOString().slice(0, 10);
    let total = 0;

    lista.forEach(o => {
      const saldo = Number(o.saldo) || 0;
      const aplicado = Number(o.aplicado) || 0;
      total += saldo;

      const vence = String(o.fecha_vencimiento || '').slice(0, 10);
      const vencida = vence !== '' && vence < hoy;

      const renglon = document.createElement('li');
      if (vencida) renglon.className = 'vencida';

      const datos = elemento('div', 'registro-ui__adeudo-datos');
      datos.append(
        elemento('strong', '', (o.concepto || 'Mensualidad') + ' · ' + (o.periodo || 'Sin periodo')),
        elemento('span', '',
          (vence ? (vencida ? 'Vencida desde el ' : 'Vence el ') + fechaCorta(vence) : 'Sin fecha de vencimiento') +
          (o.factura ? ' · ' + o.factura : ''))
      );

      const monto = elemento('div', 'registro-ui__adeudo-monto');
      monto.append(elemento('strong', '', dineroMx(saldo)));
      if (aplicado > 0) monto.append(elemento('span', '', 'de ' + dineroMx(o.monto)));

      renglon.append(datos, monto);
      adeudosLista.appendChild(renglon);
    });

    if (adeudosTotalMonto) adeudosTotalMonto.textContent = dineroMx(total);
    adeudosVacio.hidden = true;
    adeudosLista.hidden = false;
    adeudosTotal.hidden = false;
  }

  function limpiarObligaciones() {
    solicitudObligaciones++;
    pintarAdeudos(null);
    desactivarAbono();
    if (bloqueAbonar) bloqueAbonar.hidden = true;
    if (avisoAdelantado) avisoAdelantado.hidden = true;
    if (campoObligacion) campoObligacion.hidden = false;
    if (campoObligacion) {
      campoObligacion.replaceChildren();
      const opcion = document.createElement('option');
      opcion.value = '';
      opcion.textContent = 'Selecciona una mensualidad';
      campoObligacion.appendChild(opcion);
      campoObligacion.value = '';
    }
    if (contenedorObligaciones) contenedorObligaciones.hidden = true;
    if (estadoObligaciones) estadoObligaciones.textContent = '';
    if (campoMonto) campoMonto.value = '';
  }

  if (campoObligacion && campoMonto) {
    campoObligacion.addEventListener('change', () => {
      const opcion = campoObligacion.selectedOptions[0];
      const saldo = opcion?.dataset.saldo;

      if (!campoObligacion.value || saldo === undefined) {
        campoMonto.value = '';
        campoReferenciaUbb.value = referenciaBaseActual;
        return;
      }

      campoReferenciaUbb.value = opcion?.dataset.referencia || referenciaBaseActual;

      const saldoNumerico = Number(saldo);

      campoMonto.value =
        Number.isFinite(saldoNumerico) && saldoNumerico > 0
          ? saldoNumerico.toFixed(2)
          : '';
    });
  }

  // Evitar que la rueda del mouse cambie accidentalmente el monto.
  if (campoMonto) {
    campoMonto.addEventListener('wheel', (evento) => {
      evento.preventDefault();
    }, { passive: false });
  }

  async function consultarObligaciones(idCliente, idServicio) {
    if (!contenedorObligaciones || !campoObligacion || !estadoObligaciones) return;

    const actual = ++solicitudObligaciones;
    limpiarObligaciones();
    const consulta = ++solicitudObligaciones;

    contenedorObligaciones.hidden = false;
    estadoObligaciones.textContent = 'Consultando mensualidades pendientes...';
    pintarAdeudos(null, 'Consultando adeudos...');

    try {
      const parametros = new URLSearchParams({
        obtener_obligaciones: '1',
        id_cliente: String(idCliente),
        id_servicio: String(idServicio)
      });

      const respuesta = await fetch('registrar.php?' + parametros.toString(), {
        headers: { Accept: 'application/json' },
        cache: 'no-store'
      });
      const datos = await respuesta.json();

      if (
        consulta !== solicitudObligaciones ||
        String(campoCliente.value) !== String(idCliente) ||
        String(campoServicio.value) !== String(idServicio)
      ) return;

      if (!respuesta.ok || !datos.ok) {
        throw new Error(datos.mensaje || 'No se pudieron consultar las mensualidades.');
      }

      campoObligacion.replaceChildren();
      const inicial = document.createElement('option');
      inicial.value = '';
      inicial.textContent = 'Selecciona una mensualidad';
      campoObligacion.appendChild(inicial);

      const dinero = valor => Number(valor).toLocaleString('es-MX', {
        style: 'currency',
        currency: 'MXN'
      });

      (datos.obligaciones || []).forEach(obligacion => {
        const opcion = document.createElement('option');
        opcion.value = String(obligacion.id_obligacion);
        opcion.textContent =
          obligacion.concepto + ' · ' +
          (obligacion.periodo || 'Sin periodo') + ' · Saldo: ' +
          dinero(obligacion.saldo) +
          (obligacion.factura ? ' · ' + obligacion.factura : '');
        opcion.dataset.saldo = String(obligacion.saldo);
        opcion.dataset.periodo = String(obligacion.periodo || '');
        opcion.dataset.concepto = String(obligacion.concepto || '');
        opcion.dataset.monto = String(obligacion.monto);
        opcion.dataset.aplicado = String(obligacion.aplicado);
        opcion.dataset.referencia = String(obligacion.referencia_cobro || '');
        campoObligacion.appendChild(opcion);
      });

      estadoObligaciones.textContent = datos.obligaciones.length
        ? datos.obligaciones.length + ' obligación(es) pendiente(s).'
        : '';

      /*
       * Sin mensualidad (p. ej. UISP aún no genera la factura, lo hace a las 3:00 a. m.):
       * el pago se registra igual como pago adelantado. Va a UISP como crédito y, cuando
       * aparece la mensualidad, se le aplica solo. No hay nada que seleccionar.
       */
      pintarAdeudos(datos.obligaciones || [], 'Al corriente: no tiene mensualidades pendientes.');

      const sinMensualidad = datos.obligaciones.length === 0;
      campoObligacion.hidden = sinMensualidad;
      if (avisoAdelantado) avisoAdelantado.hidden = !sinMensualidad;

      if (bloqueAbonar) bloqueAbonar.hidden = datos.obligaciones.length === 0;
      revisarMetodoAbono();

      if (abonarAlCargar) {
        abonarAlCargar = false;
        if (datos.obligaciones.length) activarAbono();
      }
    } catch (error) {
      if (consulta !== solicitudObligaciones) return;
      estadoObligaciones.textContent = error.message || 'No se pudieron consultar las mensualidades.';
      pintarAdeudos(null, 'No se pudieron consultar los adeudos.');
    }
  }

  async function consultarReferenciaUbb(idCliente, idServicio) {
    const actual = ++solicitudReferencia;
    referenciaBaseActual = '';
    campoReferenciaUbb.value = 'Consultando referencia...';

    try {
      const parametros = new URLSearchParams({
        obtener_referencia_ubb: '1',
        id_cliente: String(idCliente),
        id_servicio: String(idServicio)
      });

      const respuesta = await fetch('registrar.php?' + parametros.toString(), {
        headers: { Accept: 'application/json' },
        cache: 'no-store'
      });
      const datos = await respuesta.json();

      if (
        actual !== solicitudReferencia ||
        String(campoCliente.value) !== String(idCliente) ||
        String(campoServicio.value) !== String(idServicio)
      ) return;

      if (!respuesta.ok || !datos.ok || !datos.referencia_base) {
        referenciaBaseActual = '';
        campoReferenciaUbb.value = '';
        estado.textContent = datos.mensaje || 'No se pudo obtener la referencia UBB.';
        return;
      }

      referenciaBaseActual = datos.referencia_base;
      if (!campoObligacion?.value) {
        campoReferenciaUbb.value = referenciaBaseActual;
      }
    } catch (error) {
      if (actual !== solicitudReferencia) return;
      referenciaBaseActual = '';
      campoReferenciaUbb.value = '';
      estado.textContent = 'No se pudo consultar la referencia UBB.';
    }
  }

  const texto = (valor, alternativo = '') =>
    valor !== null && valor !== undefined && String(valor).trim() !== ''
      ? String(valor).trim()
      : alternativo;

  function elemento(tag, clase, contenido) {
    const nodo = document.createElement(tag);
    nodo.className = clase;
    nodo.textContent = contenido;
    return nodo;
  }

  function nombreCompleto(item) {
    return [
      item.nombre,
      item.apellido_paterno,
      item.apellido_materno
    ].filter(Boolean).join(' ') || 'Cliente sin nombre';
  }

  function agruparClientes(lista) {
    const grupos = new Map();

    lista.forEach(item => {
      const id = String(item.id_cliente);
      if (!grupos.has(id)) {
        grupos.set(id, {
          ...item,
          servicios: []
        });
      }

      if (item.id_servicio !== null && item.id_servicio !== undefined) {
        const grupo = grupos.get(id);
        if (!grupo.servicios.some(s => String(s.id_servicio) === String(item.id_servicio))) {
          grupo.servicios.push({
            id_servicio: item.id_servicio,
            codigo_servicio: item.codigo_servicio,
            estado_servicio: item.estado_servicio,
            paquete: item.paquete_referencia,
            direccion: item.direccion
          });
        }
      }
    });

    return Array.from(grupos.values());
  }

  // Iniciales del cliente para el avatar: nombre + apellido paterno ("Jesus Hidalgo" → "JH").
  function iniciales(item) {
    const letras = [item.nombre, item.apellido_paterno]
      .map(parte => String(parte || '').trim().charAt(0))
      .filter(Boolean)
      .join('');
    return (letras || '?').toLocaleUpperCase('es');
  }

  function avatarIniciales(nodo, item) {
    nodo.textContent = iniciales(item);
    nodo.classList.add('registro-ui__avatar-iniciales');
  }

  // Dirección con su etiqueta; el ícono de ubicación lo pone el CSS.
  function pintarDireccion(nodo, textoDireccion) {
    nodo.replaceChildren(
      elemento('span', 'registro-ui__direccion-etiqueta', 'Dirección'),
      elemento('span', 'registro-ui__direccion-texto', textoDireccion)
    );
  }

  function mostrarResultados(lista) {
    resultados.replaceChildren();

    const clientes = agruparClientes(lista);
    resultados.hidden = clientes.length === 0;

    clientes.forEach(item => {
      const nombre = nombreCompleto(item);
      const boton = document.createElement('button');
      boton.type = 'button';
      boton.className = 'registro-ui__resultado';

      const info = document.createElement('span');
      info.className = 'registro-ui__resultado-info';

      info.appendChild(elemento(
        'strong',
        'registro-ui__resultado-nombre',
        nombre
      ));

      info.appendChild(elemento(
        'span',
        'registro-ui__resultado-meta',
        'Cliente: ' + texto(item.id_cliente)
      ));

      const telefono = texto(item.telefono);
      if (telefono) {
        info.appendChild(elemento(
          'span',
          'registro-ui__resultado-meta',
          'Teléfono: ' + telefono
        ));
      }

      info.appendChild(elemento(
        'span',
        'registro-ui__resultado-servicio',
        item.servicios.length + ' servicio(s) asociado(s)'
      ));

      const avatar = elemento('span', 'registro-ui__resultado-avatar', '');
      avatarIniciales(avatar, item);

      boton.append(
        avatar,
        info,
        elemento('span', 'registro-ui__resultado-flecha', '›')
      );

      boton.addEventListener('click', () => seleccionarCliente(item, nombre));
      resultados.appendChild(boton);
    });
  }

  function seleccionarCliente(item, nombre) {
    campoCliente.value = item.id_cliente || '';
    campoServicio.value = '';
    limpiarReferenciaUbb();
    limpiarObligaciones();

    document.getElementById('clienteSeleccionadoNombre').textContent = nombre;

    const avatarSeleccionado = clienteSeleccionado.querySelector('.registro-ui__seleccionado-avatar');
    if (avatarSeleccionado) avatarIniciales(avatarSeleccionado, item);
    document.getElementById('clienteSeleccionadoId').textContent =
      'ID del cliente: ' + texto(item.id_cliente);

    document.getElementById('clienteSeleccionadoTelefono').textContent =
      'Teléfono: ' + texto(item.telefono, 'No disponible');

    document.getElementById('clienteSeleccionadoServicio').textContent =
      'Selecciona el servicio que corresponde al pago';

    document.getElementById('clienteSeleccionadoEstado').textContent = '';

    const direccionAnterior = document.getElementById('clienteSeleccionadoDireccion');
    if (direccionAnterior) {
      direccionAnterior.textContent = '';
      direccionAnterior.hidden = true;
    }

    clienteVacio.hidden = true;
    clienteSeleccionado.hidden = false;
    buscador.value = nombre;
    estado.textContent = 'Selecciona un servicio';

    resultados.replaceChildren();
    resultados.hidden = true;

    if (!serviciosCliente) {
      serviciosCliente = document.createElement('div');
      serviciosCliente.className = 'registro-ui__selector-servicios';
      const datos = clienteSeleccionado.querySelector('.registro-ui__seleccionado-datos');
      datos.insertAdjacentElement('afterend', serviciosCliente);
    }

    serviciosCliente.replaceChildren();
    serviciosCliente.appendChild(elemento(
      'strong',
      'registro-ui__selector-titulo',
      'Servicios de este cliente'
    ));

    if (item.servicios.length === 0) {
      serviciosCliente.appendChild(elemento(
        'p',
        'registro-ui__sin-servicios',
        'Este cliente no tiene servicios asociados. Para registrar un pago, ' +
        'primero debe tener un servicio en la plataforma administrativa.'
      ));

      // Todo pago va ligado a un servicio: sin servicio no se puede registrar.
      document.getElementById('clienteSeleccionadoServicio').textContent =
        'Sin servicio: no se puede registrar el pago';
      estado.textContent = 'El cliente no tiene servicios';
      return;
    }

    item.servicios.forEach(servicio => {
      const boton = document.createElement('button');
      boton.type = 'button';
      boton.className = 'registro-ui__resultado';
      boton.dataset.idServicio = String(servicio.id_servicio);

      const codigo = texto(
        servicio.codigo_servicio,
        'Servicio #' + servicio.id_servicio
      );

      boton.appendChild(elemento(
        'strong',
        'registro-ui__resultado-nombre',
        codigo
      ));

      // La dirección es lo que distingue los servicios de un mismo cliente.
      const direccion = texto(servicio.direccion, 'Sin dirección registrada');
      boton.appendChild(elemento(
        'span',
        'registro-ui__resultado-direccion',
        direccion
      ));

      boton.appendChild(elemento(
        'span',
        'registro-ui__resultado-meta',
        'ID del servicio: ' + servicio.id_servicio +
          (texto(servicio.paquete) ? ' · ' + texto(servicio.paquete) : '')
      ));

      boton.appendChild(elemento(
        'span',
        'registro-ui__resultado-servicio',
        'Estado: ' + texto(servicio.estado_servicio, 'No disponible')
      ));

      boton.addEventListener('click', () => {
        campoServicio.value = servicio.id_servicio;
        consultarReferenciaUbb(item.id_cliente, servicio.id_servicio);
        consultarObligaciones(item.id_cliente, servicio.id_servicio);

        document.getElementById('clienteSeleccionadoServicio').textContent =
          codigo + ' · ID ' + servicio.id_servicio;

        const campoDireccion = document.getElementById('clienteSeleccionadoDireccion');
        if (campoDireccion) {
          pintarDireccion(campoDireccion, direccion);
          campoDireccion.hidden = false;
        }

        document.getElementById('clienteSeleccionadoEstado').textContent =
          'Estado: ' + texto(servicio.estado_servicio, 'No disponible');

        serviciosCliente.replaceChildren();
        estado.textContent = 'Cliente y servicio seleccionados';
      });

      serviciosCliente.appendChild(boton);
    });

    // Seleccionar automáticamente cuando el cliente tiene un solo servicio.
    if (item.servicios.length === 1) {
      const botonUnico = serviciosCliente.querySelector(
        'button.registro-ui__resultado'
      );
      botonUnico?.click();
    }
  }

  function limpiarSeleccion() {
    solicitud++;
    clearTimeout(temporizador);

    campoCliente.value = '';
    campoServicio.value = '';
    limpiarReferenciaUbb();
    limpiarObligaciones();
    clienteSeleccionado.hidden = true;
    clienteVacio.hidden = false;
    buscador.value = '';
    estado.textContent = 'Busca otro cliente';

    if (serviciosCliente) serviciosCliente.replaceChildren();

    resultados.replaceChildren();
    resultados.hidden = true;
    buscador.focus();
  }

  async function buscar(termino) {
    const actual = ++solicitud;
    estado.textContent = 'Buscando clientes...';
    resultados.replaceChildren();
    resultados.hidden = true;

    try {
      const url = 'registrar.php?buscar_clientes=1&q=' + encodeURIComponent(termino);
      const respuesta = await fetch(url, {
        headers: { Accept: 'application/json' }
      });

      if (!respuesta.ok) throw new Error('Consulta no disponible');

      const datos = await respuesta.json();
      if (actual !== solicitud) return;
      if (!datos.ok) throw new Error('Consulta no disponible');

      const lista = datos.resultados || [];
      mostrarResultados(lista);

      estado.textContent = lista.length
        ? agruparClientes(lista).length + ' cliente(s). Selecciona uno.'
        : 'No se encontraron clientes.';

    } catch (error) {
      if (actual !== solicitud) return;
      estado.textContent = 'No se pudo consultar la base de datos.';
    }
  }

  buscador.addEventListener('input', () => {
    clearTimeout(temporizador);
    solicitud++;

    campoCliente.value = '';
    campoServicio.value = '';
    limpiarReferenciaUbb();
    limpiarObligaciones();
    clienteSeleccionado.hidden = true;
    clienteVacio.hidden = false;

    if (serviciosCliente) serviciosCliente.replaceChildren();

    resultados.replaceChildren();
    resultados.hidden = true;

    const termino = buscador.value.trim();

    if (termino.length < 1) {
      estado.textContent = 'Escribe al menos 1 carácter';
      return;
    }

    temporizador = setTimeout(() => buscar(termino), 350);
  });

  cambiarCliente?.addEventListener('click', limpiarSeleccion);

  /*
   * Desde Adeudos: registrar.php?cliente=12&servicio=34&abonar=1 abre el
   * formulario con ese cliente y servicio ya elegidos y el abono activado.
   */
  async function precargarDesdeUrl() {
    const parametros = new URLSearchParams(window.location.search);
    const idCliente = parametros.get('cliente');
    const idServicio = parametros.get('servicio');

    if (!/^\d+$/.test(idCliente || '')) return;

    estado.textContent = 'Cargando cliente...';

    try {
      const respuesta = await fetch(
        'registrar.php?buscar_clientes=1&q=' + encodeURIComponent(idCliente),
        { headers: { Accept: 'application/json' } }
      );
      const datos = await respuesta.json();
      if (!respuesta.ok || !datos.ok) throw new Error();

      const cliente = agruparClientes(datos.resultados || [])
        .find(c => String(c.id_cliente) === idCliente);

      if (!cliente) {
        estado.textContent = 'No se encontró el cliente ' + idCliente + '. Búscalo a mano.';
        return;
      }

      abonarAlCargar = parametros.get('abonar') === '1';
      seleccionarCliente(cliente, nombreCompleto(cliente));

      // Con un solo servicio ya se eligió solo; con varios, se elige el que viene en la liga.
      if (/^\d+$/.test(idServicio || '') && String(campoServicio.value) !== idServicio) {
        serviciosCliente
          ?.querySelector('button[data-id-servicio="' + idServicio + '"]')
          ?.click();
      }

      if (!campoServicio.value) abonarAlCargar = false;
    } catch (error) {
      estado.textContent = 'No se pudo cargar el cliente. Búscalo a mano.';
    }
  }

  precargarDesdeUrl();
})();
