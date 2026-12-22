// ===========================================================
// KantinKita — Online Cloud Storage API (Vercel Serverless)
// Mendukung otomatis:
// 1. Upstash Redis / Vercel KV (UPSTASH_REDIS_REST_URL / KV_REST_API_URL)
// 2. Firebase Realtime Database (FIREBASE_DB_URL)
// ===========================================================

const DEFAULT_SYS_PAY = {
  bcaRek: '5270192837',
  briRek: '034101001928374',
  mandiriRek: '1270001928374',
  gopayNo: '081215701001',
  ovoNo: '081215701001',
  danaNo: '081215701001',
  merchantName: 'KANTINKITA UNIV TRILOGI',
  nmid: 'ID1026001574321',
  qrisImage: '',
};

const KEYS = {
  users: 'kk:v3:users',
  menus: 'kk:v3:menus',
  orders: 'kk:v3:orders',
  chats: 'kk:v3:chats',
  sysPay: 'kk:v3:sysPay',
};

function detectProvider() {
  // 1. Standard Upstash Redis / Vercel KV env vars
  let url = process.env.UPSTASH_REDIS_REST_URL || process.env.KV_REST_API_URL;
  let token = process.env.UPSTASH_REDIS_REST_TOKEN || process.env.KV_REST_API_TOKEN;

  // Also detect custom-prefixed Vercel Storage Redis env vars (e.g. KANTINKITA_KV_REST_API_URL)
  if (!url || !token) {
    for (const k of Object.keys(process.env)) {
      if (k.endsWith('_REST_API_URL') || k.endsWith('_REDIS_REST_URL')) {
        const tokenKey = k.replace(/_URL$/, '_TOKEN');
        if (process.env[k] && process.env[tokenKey]) {
          url = process.env[k];
          token = process.env[tokenKey];
          break;
        }
      }
    }
  }

  if (url && token) {
    return {
      type: 'upstash',
      driver: 'upstash-redis',
      database: 'Vercel Online Storage (Redis)',
      url: url.replace(/\/+$/, ''),
      token,
    };
  }

  // 2. Firebase Realtime Database
  if (process.env.FIREBASE_DB_URL) {
    return {
      type: 'firebase',
      driver: 'firebase-rtdb',
      database: 'Firebase Online Storage',
      url: process.env.FIREBASE_DB_URL.replace(/\/+$/, ''),
      secret: process.env.FIREBASE_DB_SECRET || '',
    };
  }

  return null;
}

async function upstashCmd(provider, commandArray) {
  const res = await fetch(provider.url, {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${provider.token}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify(commandArray),
  });
  if (!res.ok) {
    const text = await res.text().catch(() => '');
    throw new Error(`Upstash error ${res.status}: ${text.slice(0, 200)}`);
  }
  const data = await res.json();
  if (data.error) throw new Error(data.error);
  return data.result;
}

function safeParse(raw, fallback) {
  if (raw === null || raw === undefined) return fallback;
  if (typeof raw !== 'string') return raw;
  try {
    return JSON.parse(raw);
  } catch {
    return fallback;
  }
}

async function loadAll(provider) {
  if (provider.type === 'upstash') {
    const vals = await upstashCmd(provider, [
      'MGET',
      KEYS.users,
      KEYS.menus,
      KEYS.orders,
      KEYS.chats,
      KEYS.sysPay,
    ]);
    const arr = Array.isArray(vals) ? vals : [];
    return {
      users: safeParse(arr[0], []),
      menus: safeParse(arr[1], []),
      orders: safeParse(arr[2], []),
      chats: safeParse(arr[3], []),
      sysPay: safeParse(arr[4], null) || DEFAULT_SYS_PAY,
    };
  }

  if (provider.type === 'firebase') {
    const auth = provider.secret ? `?auth=${encodeURIComponent(provider.secret)}` : '';
    const res = await fetch(`${provider.url}/kantinkita_v3.json${auth}`);
    if (!res.ok) throw new Error(`Firebase GET error ${res.status}`);
    const data = (await res.json()) || {};
    return {
      users: Array.isArray(data.users) ? data.users : [],
      menus: Array.isArray(data.menus) ? data.menus : [],
      orders: Array.isArray(data.orders) ? data.orders : [],
      chats: Array.isArray(data.chats) ? data.chats : [],
      sysPay: data.sysPay && typeof data.sysPay === 'object' ? data.sysPay : DEFAULT_SYS_PAY,
    };
  }

  throw new Error('No storage provider configured');
}

async function saveKey(provider, field, value) {
  if (provider.type === 'upstash') {
    await upstashCmd(provider, ['SET', KEYS[field], JSON.stringify(value)]);
    return;
  }

  if (provider.type === 'firebase') {
    const auth = provider.secret ? `?auth=${encodeURIComponent(provider.secret)}` : '';
    const res = await fetch(`${provider.url}/kantinkita_v3/${field}.json${auth}`, {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(value),
    });
    if (!res.ok) throw new Error(`Firebase PUT error ${res.status}`);
    return;
  }

  throw new Error('No storage provider configured');
}

async function readJsonBody(req) {
  if (req.body !== undefined && req.body !== null) {
    if (typeof req.body === 'string') {
      return req.body ? JSON.parse(req.body) : null;
    }
    return req.body;
  }
  return new Promise((resolve, reject) => {
    let raw = '';
    req.on('data', (chunk) => {
      raw += chunk;
    });
    req.on('end', () => {
      try {
        resolve(raw ? JSON.parse(raw) : null);
      } catch (e) {
        reject(e);
      }
    });
    req.on('error', reject);
  });
}

module.exports = async function handler(req, res) {
  res.setHeader('Content-Type', 'application/json; charset=utf-8');
  res.setHeader('Access-Control-Allow-Origin', '*');
  res.setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
  res.setHeader('Access-Control-Allow-Headers', 'Content-Type');
  res.setHeader('Cache-Control', 'no-store, max-age=0');

  if (req.method === 'OPTIONS') {
    return res.status(200).end();
  }

  const action = (req.query && req.query.action) || 'status';
  const provider = detectProvider();

  if (!provider) {
    return res.status(200).json({
      ok: false,
      configured: false,
      driver: 'local',
      database: 'localStorage',
      error:
        'Online storage belum dihubungkan di Vercel. Tambahkan Upstash Redis di Vercel Dashboard -> Storage lalu Redeploy.',
    });
  }

  try {
    if (action === 'status') {
      return res.status(200).json({
        ok: true,
        configured: true,
        driver: provider.driver,
        database: provider.database,
      });
    }

    if (action === 'load') {
      const data = await loadAll(provider);
      return res.status(200).json({
        ok: true,
        driver: provider.driver,
        database: provider.database,
        users: data.users,
        menus: data.menus,
        orders: data.orders,
        chats: data.chats,
        sysPay: data.sysPay,
      });
    }

    const input = await readJsonBody(req);

    if (action === 'save_users' && Array.isArray(input)) {
      await saveKey(provider, 'users', input);
      return res.status(200).json({ ok: true });
    }

    if (action === 'save_menus' && Array.isArray(input)) {
      await saveKey(provider, 'menus', input);
      return res.status(200).json({ ok: true });
    }

    if (action === 'save_orders' && Array.isArray(input)) {
      await saveKey(provider, 'orders', input);
      return res.status(200).json({ ok: true });
    }

    if (action === 'save_chats' && Array.isArray(input)) {
      await saveKey(provider, 'chats', input);
      return res.status(200).json({ ok: true });
    }

    if (action === 'save_sys_pay' && input && typeof input === 'object') {
      await saveKey(provider, 'sysPay', input);
      return res.status(200).json({ ok: true });
    }

    if (action === 'save_all' && input && typeof input === 'object') {
      await Promise.all([
        Array.isArray(input.users) ? saveKey(provider, 'users', input.users) : Promise.resolve(),
        Array.isArray(input.menus) ? saveKey(provider, 'menus', input.menus) : Promise.resolve(),
        Array.isArray(input.orders) ? saveKey(provider, 'orders', input.orders) : Promise.resolve(),
        Array.isArray(input.chats) ? saveKey(provider, 'chats', input.chats) : Promise.resolve(),
        input.sysPay && typeof input.sysPay === 'object'
          ? saveKey(provider, 'sysPay', input.sysPay)
          : Promise.resolve(),
      ]);
      return res.status(200).json({ ok: true });
    }

    return res.status(400).json({ ok: false, error: 'Invalid action or payload' });
  } catch (err) {
    return res.status(500).json({ ok: false, error: err.message || 'Server error' });
  }
};
