import { createClient } from "https://esm.sh/@supabase/supabase-js@2";

const SUPABASE_URL = "https://zjyjimtggsefldtcchzq.supabase.co";
// Ganti dengan Publishable key penuh (klik tombol Copy di dashboard Supabase > API Keys)
const SUPABASE_ANON_KEY = "sb_publishable_kcM40FJeb2-ixW5AYTo3ww_WDSxd...";

export const supabase = createClient(SUPABASE_URL, SUPABASE_ANON_KEY);

const MENU_CACHE_KEY = "kantinkita_menus_cache";
const MSG_CACHE_KEY = "kantinkita_messages_cache";

export async function getMenus() {
    const { data, error } = await supabase
        .from("menus")
        .select("*")
        .order("updated_at", { ascending: false });

    if (error) {
        console.warn("Gagal ambil menu dari Supabase, pakai cache lokal:", error.message);
        return JSON.parse(localStorage.getItem(MENU_CACHE_KEY) || "[]");
    }
    localStorage.setItem(MENU_CACHE_KEY, JSON.stringify(data || []));
    return data || [];
}

export async function addMenu(menu) {
    const { data, error } = await supabase
        .from("menus")
        .insert({
            tenant_name: menu.tenant_name.trim(),
            name: menu.name.trim(),
            price: Number(menu.price),
            stock: Number(menu.stock),
            image_url: menu.image_url ? menu.image_url.trim() ||
                updated_at : new Date().toISOString(),
        })
        .select()
        .single();
    if (error) throw error;
    return data;
}

export async function updateMenuStock(id, stock) {
    const { error } = await supabase
        .from("menus")
        .update({
            stock: Math.max(0, Number(stock)),
            updated_at: new Date().toISOString(),
        })
        .eq("id", id);
    if (error) throw error;
}

export async function deleteMenu(id) {
    const { error } = await supabase.from("menus").delete().eq("id", id);
    if (error) throw error;
}

export async function getMessages() {
    const { data, error } = await supabase
        .from("messages")
        .select("*")
        .order("created_at", { ascending: false });

    if (error) {
        console.warn("Gagal ambil pesan, pakai cache lokal:", error.message);
        return JSON.parse(localStorage.getItem(MSG_CACHE_KEY) || "[]");
    }
    localStorage.setItem(MSG_CACHE_KEY, JSON.stringify(data || []));
    return data || [];
}

export async function sendMessage({ sender_name, tenant_name, body }) {
    const { data, error } = await supabase
        .from("messages")
        .insert({
            sender_name: sender_name.trim(),
            tenant_name: tenant_name.trim(),
            body: body.trim(),
        })
        .select()
        .single();
    if (error) throw error;
    return data;
}

export function subscribeRealtime({ onMenusChange, onMessagesChange }) {
    const channel = supabase
        .channel("kantinkita-realtime")
        .on(
            "postgres_changes", { event: "*", schema: "public", table: "menus" },
            async() => onMenusChange(await getMenus())
        )
        .on(
            "postgres_changes", { event: "*", schema: "public", table: "messages" },
            async() => onMessagesChange(await getMessages())
        )
        .subscribe();

    return channel;
}