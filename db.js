import { createClient } from "https://esm.sh/@supabase/supabase-js@2";

const SUPABASE_URL = "https://PROJECT_REF.supabase.co";
const SUPABASE_KEY = "ANON_KEY_KAMU";
const TABLE = "kantin_storage";

export const sb = createClient(SUPABASE_URL, SUPABASE_KEY);

// Baca data (pakai cache lokal dulu biar instan, lalu ambil dari cloud)
export async function loadData(key, fallback = null) {
  const cached = localStorage.getItem(key);
  let value = cached ? JSON.parse(cached) : fallback;

  const { data } = await sb.from(TABLE).select("value").eq("key", key).maybeSingle();
  if (data) {
    value = data.value;
    localStorage.setItem(key, JSON.stringify(value));
  }
  return value;
}

// Simpan data ke cloud + cache lokal
export async function saveData(key, value) {
  localStorage.setItem(key, JSON.stringify(value));
  await sb.from(TABLE).upsert(
    { key, value, updated_at: new Date().toISOString() },
    { onConflict: "key" }
  );
}

// Dengarkan perubahan realtime dari HP/laptop lain
export function watchData(key, callback) {
  return sb
    .channel("watch-" + key)
    .on(
      "postgres_changes",
      { event: "*", schema: "public", table: TABLE, filter: `key=eq.${key}` },
      (payload) => {
        const next = payload.new?.value;
        if (next !== undefined) {
          localStorage.setItem(key, JSON.stringify(next));
          callback(next);
        }
      }
    )
    .subscribe();
}