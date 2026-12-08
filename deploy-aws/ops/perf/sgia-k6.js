// Escenarios de rendimiento y calidad de SGIA (k6). Los corre ops/perf/runner.sh en la EC2 generadora.
// Variables: BASE_URL, PERF_EMAIL, PERF_PASSWORD y SCENARIO (smoke | carga | estres | ocr). Solo lecturas:
// el escaneo de facturas (/invoices/scan) lee la imagen y devuelve el borrador sin guardar nada.
import http from 'k6/http';
import { check, fail, sleep } from 'k6';

const BASE = __ENV.BASE_URL;
const HOST = BASE.replace(/^https:\/\//, '');
const SCENARIO = __ENV.SCENARIO || 'smoke';

const SCENARIOS = {
  smoke: {
    calidad: { executor: 'per-vu-iterations', vus: 1, iterations: 1, exec: 'quality' },
    navegacion: { executor: 'constant-vus', vus: 1, duration: '1m', startTime: '5s', exec: 'browse' },
  },
  // Hora punta del pañol (SLA-01 y SLA-03).
  carga: {
    carga: {
      executor: 'ramping-vus',
      exec: 'browse',
      stages: [{ duration: '2m', target: 30 }, { duration: '8m', target: 30 }, { duration: '1m', target: 0 }],
    },
  },
  // Punto de quiebre y autoescalado de la API (objetivo CPU 60 %).
  estres: {
    estres: {
      executor: 'ramping-vus',
      exec: 'browse',
      stages: [
        { duration: '5m', target: 50 },
        { duration: '5m', target: 100 },
        { duration: '5m', target: 150 },
        { duration: '2m', target: 0 },
      ],
    },
  },
  // /invoices/scan limita a 10 por minuto por usuario (throttle:sensitive): una lectura cada ~7 s.
  ocr: { ocr: { executor: 'constant-vus', vus: 1, duration: '3m', exec: 'ocr' } },
};

const COMMON = { http_req_failed: ['rate<0.01'], checks: ['rate>0.99'] };
const API = {
  ...COMMON,
  'http_req_duration{tipo:api}': ['p(95)<1500'], // SLA-03
  'http_req_duration{sla:sla01}': ['p(95)<2000'], // SLA-01 préstamos e inventario
};
const THRESHOLDS = {
  smoke: API,
  carga: API,
  estres: {}, // se informa, no se exige: busca dónde se rompe
  ocr: { ...COMMON, 'http_req_duration{tipo:ocr}': ['p(95)<5000'] }, // SLA-02
};

export const options = {
  scenarios: SCENARIOS[SCENARIO],
  thresholds: THRESHOLDS[SCENARIO],
  summaryTrendStats: ['avg', 'med', 'p(90)', 'p(95)', 'max'],
};

const INVOICES = SCENARIO === 'ocr'
  ? ['prueba1', 'prueba2', 'prueba3'].map((name) => ({ name, data: open(`./${name}.jpeg`, 'b') }))
  : [];

// Un solo login para toda la prueba: /api/login limita a 5 intentos por minuto por correo e IP.
export function setup() {
  const res = http.post(
    `${BASE}/api/login`,
    JSON.stringify({ email: __ENV.PERF_EMAIL, password: __ENV.PERF_PASSWORD, device_name: 'web' }),
    { headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, tags: { tipo: 'login' } },
  );
  if (res.status !== 200) fail(`login respondió ${res.status}: revisa PERF_EMAIL y PERF_PASSWORD`);
  const role = res.json('user.role');
  if (SCENARIO === 'ocr' && role !== 'DIR-01') fail(`ocr requiere un usuario DIR-01 (PERF_EMAIL es ${role})`);
  return { token: res.json('token'), role };
}

const auth = (d) => ({ Authorization: `Bearer ${d.token}`, Accept: 'application/json' });

function api(d, path, sla = 'sla03') {
  const res = http.get(`${BASE}${path}`, { headers: auth(d), tags: { tipo: 'api', sla, name: path.split('?')[0] } });
  check(res, { [`${path.split('?')[0]} 200`]: (r) => r.status === 200 });
}

// Recorrido de un usuario: la SPA y los listados más usados. /api/health no entra: limita a 60 por minuto por IP.
export function browse(d) {
  const page = http.get(`${BASE}/`, { tags: { tipo: 'web' } });
  check(page, { 'SPA 200': (r) => r.status === 200 });
  api(d, '/api/me');
  api(d, '/api/products?page=1', 'sla01');
  api(d, '/api/locations');
  if (d.role === 'PAN-01' || d.role === 'DIR-01') api(d, '/api/loans', 'sla01');
  sleep(1 + Math.random() * 2);
}

export function quality() {
  const plain = http.get(`http://${HOST}/`, {
    redirects: 0,
    responseCallback: http.expectedStatuses(301),
    tags: { tipo: 'calidad' },
  });
  check(plain, {
    'HTTP redirige a HTTPS (301)': (r) => r.status === 301 && (r.headers.Location || '').startsWith('https://'),
  });

  const home = http.get(`${BASE}/`, { tags: { tipo: 'calidad' } });
  check(home, {
    'cabecera HSTS': (r) => !!r.headers['Strict-Transport-Security'],
    'cabecera CSP': (r) => !!r.headers['Content-Security-Policy'],
    'X-Frame-Options DENY': (r) => r.headers['X-Frame-Options'] === 'DENY',
    'X-Content-Type-Options nosniff': (r) => r.headers['X-Content-Type-Options'] === 'nosniff',
  });

  const anonymous = http.get(`${BASE}/api/me`, {
    headers: { Accept: 'application/json' },
    responseCallback: http.expectedStatuses(401),
    tags: { tipo: 'calidad' },
  });
  check(anonymous, {
    'sin token: 401 sin detalles internos': (r) => r.status === 401 && !/trace|exception|vendor\//i.test(r.body),
  });

  const health = http.get(`${BASE}/api/health`, { tags: { tipo: 'calidad' } });
  check(health, {
    '/api/health 200 con BD y almacenamiento ok': (r) =>
      r.status === 200 && r.json('checks.database') === 'ok' && r.json('checks.storage') === 'ok',
  });

  // shortcut: revisa solo el JS que enlaza index.html, no los chunks diferidos; recorrerlos si se agregan claves.
  const scripts = [...home.body.matchAll(/src="(\/assets\/[^"]+\.js)"/g)].map((m) => m[1]);
  check(scripts, { 'index.html enlaza su JS': (s) => s.length > 0 });
  for (const src of scripts) {
    const js = http.get(`${BASE}${src}`, { tags: { tipo: 'calidad' } });
    check(js, { 'JS público sin la clave de los usuarios de prueba': (r) => !r.body.includes('Admin1234!') });
  }
}

export function ocr(d) {
  const invoice = INVOICES[__ITER % INVOICES.length];
  const res = http.post(
    `${BASE}/api/invoices/scan`,
    { invoice_file: http.file(invoice.data, `${invoice.name}.jpeg`, 'image/jpeg') },
    { headers: auth(d), tags: { tipo: 'ocr' }, timeout: '60s' },
  );
  check(res, { 'OCR 200 con borrador de productos': (r) => r.status === 200 && Array.isArray(r.json('draft_products')) });
  sleep(7);
}
