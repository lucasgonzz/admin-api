/*
 * Prueba que EJECUTA el aviso de visto que admin-api inserta en la página del recap anual (misión recap-anual-link).
 *
 * No busca palabras: saca el script de la constante AVISO_JS de app/Services/ClientRecapService.php, le pone un destino
 * y lo corre con un `document` y un `navigator` simulados, disparando eventos como lo haría un navegador.
 *
 *   node --test tests/recap-aviso.test.cjs
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');

const DESTINO = 'https://api-admin.ejemplo.test/recap/ABCDEFGHIJKLMNOPQRSTUVWX/visto';

/** Script del aviso, tal cual está en el servicio, con el destino puesto. */
function cargar_script() {
	const fuente = fs.readFileSync(path.join(__dirname, '..', 'app', 'Services', 'ClientRecapService.php'), 'utf8');
	const coincidencia = fuente.match(/<<<'JS'\n([\s\S]*?)\nJS;/);
	assert.ok(coincidencia, 'No se encontró la constante AVISO_JS (nowdoc JS) en ClientRecapService.php');
	assert.ok(coincidencia[1].indexOf('__DESTINO__') !== -1, 'El script no tiene el marcador __DESTINO__');
	return coincidencia[1].split('__DESTINO__').join(JSON.stringify(DESTINO).slice(1, -1));
}

/**
 * Ejecuta el script con un navegador simulado.
 *
 * @param {object} opciones beacon: 'ok' | 'falla' | 'ausente'; fetch: 'ok' | 'ausente'
 * @returns {{ enviados: string[], disparar: function, oyentes: object }}
 */
function montar(opciones) {
	const enviados = [];
	const oyentes = {};
	const documento = {
		addEventListener(tipo, funcion, captura) {
			oyentes[tipo] = { funcion, captura };
		},
	};
	const navegador = {};
	if (opciones.beacon !== 'ausente') {
		navegador.sendBeacon = (url) => {
			enviados.push('beacon ' + url);
			return opciones.beacon === 'ok';
		};
	}
	const traer = opciones.fetch === 'ausente' ? undefined : (url, init) => {
		enviados.push('fetch ' + url + ' ' + init.method + ' keepalive=' + init.keepalive + ' mode=' + init.mode);
		return Promise.resolve();
	};
	new Function('document', 'navigator', 'fetch', cargar_script())(documento, navegador, traer);
	return {
		enviados,
		oyentes,
		disparar: (evento) => oyentes[evento.type].funcion(evento),
	};
}

const toque = { type: 'pointerup', isTrusted: true };
const clic = { type: 'click', isTrusted: true };
const tecla = (key, confiable = true) => ({ type: 'keydown', key, isTrusted: confiable });

test('no manda nada al cargar la página', () => {
	const pagina = montar({ beacon: 'ok' });
	assert.deepStrictEqual(pagina.enviados, []);
});

test('escucha pointerup, click y keydown en la fase de captura', () => {
	const pagina = montar({ beacon: 'ok' });
	assert.deepStrictEqual(Object.keys(pagina.oyentes).sort(), ['click', 'keydown', 'pointerup']);
	Object.keys(pagina.oyentes).forEach((tipo) => assert.strictEqual(pagina.oyentes[tipo].captura, true));
});

test('un evento sintético (isTrusted falso) no avisa', () => {
	const pagina = montar({ beacon: 'ok' });
	pagina.disparar({ type: 'pointerup', isTrusted: false });
	pagina.disparar({ type: 'click', isTrusted: false });
	pagina.disparar(tecla('Enter', false));
	assert.deepStrictEqual(pagina.enviados, []);
});

test('Tab y otras teclas no avisan', () => {
	const pagina = montar({ beacon: 'ok' });
	['Tab', 'a', 'Escape', 'Shift', 'ArrowLeft', 'ArrowDown', 'F5'].forEach((k) => pagina.disparar(tecla(k)));
	assert.deepStrictEqual(pagina.enviados, []);
});

test('Enter, espacio y flecha derecha sí avisan (una vez cada carga)', () => {
	['Enter', ' ', 'ArrowRight'].forEach((k) => {
		const pagina = montar({ beacon: 'ok' });
		pagina.disparar(tecla(k));
		assert.deepStrictEqual(pagina.enviados, ['beacon ' + DESTINO], 'tecla ' + JSON.stringify(k));
	});
});

test('un toque más el clic que lo sigue mandan UN solo aviso', () => {
	const pagina = montar({ beacon: 'ok' });
	pagina.disparar(toque);
	pagina.disparar(clic);
	pagina.disparar(tecla('Enter'));
	assert.deepStrictEqual(pagina.enviados, ['beacon ' + DESTINO]);
});

test('si el beacon no sale (devuelve false) usa fetch POST keepalive no-cors, y una sola vez', () => {
	const pagina = montar({ beacon: 'falla' });
	pagina.disparar(toque);
	pagina.disparar(clic);
	assert.deepStrictEqual(pagina.enviados, ['beacon ' + DESTINO, 'fetch ' + DESTINO + ' POST keepalive=true mode=no-cors']);
});

test('si el navegador no tiene sendBeacon usa fetch', () => {
	const pagina = montar({ beacon: 'ausente' });
	pagina.disparar(clic);
	assert.deepStrictEqual(pagina.enviados, ['fetch ' + DESTINO + ' POST keepalive=true mode=no-cors']);
});

test('sin beacon ni fetch no lanza ni frena el recap', () => {
	const pagina = montar({ beacon: 'ausente', fetch: 'ausente' });
	assert.doesNotThrow(() => pagina.disparar(clic));
	assert.deepStrictEqual(pagina.enviados, []);
});
