// VTA-05 · Carrito del catálogo público de cursos: se guarda en este navegador, uno por empresa vendedora. No guarda datos
// personales: solo el curso, su precio mostrado y los cupos. El precio vale el del servidor al solicitar la compra.

export type CartItem = { slug: string; title: string; price: number; allows_company_purchase: boolean; min_company_seats: number | null; seats?: number };

const key = (catalog: string) => `escudo.cart.${catalog.toLowerCase()}`;
const store = () => {
  try {
    return window.localStorage;
  } catch {
    return null;
  }
};
export const CART_EVENT = "escudo:cart";

export function cartItems(catalog: string): CartItem[] {
  try {
    return JSON.parse(store()?.getItem(key(catalog)) ?? "[]") as CartItem[];
  } catch {
    return [];
  }
}

function save(catalog: string, items: CartItem[]) {
  store()?.setItem(key(catalog), JSON.stringify(items.slice(0, 10)));
  window.dispatchEvent(new CustomEvent(CART_EVENT, { detail: { catalog } }));
}

export const addToCart = (catalog: string, item: CartItem) => save(catalog, [...cartItems(catalog).filter((i) => i.slug !== item.slug), item]);
export const removeFromCart = (catalog: string, slug: string) => save(catalog, cartItems(catalog).filter((i) => i.slug !== slug));

export const clearCart = (catalog: string) => save(catalog, []);
