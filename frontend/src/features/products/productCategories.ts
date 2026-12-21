/**
 * Product category list used by the "By Category" filter on Products & Product Picker.
 * Add your official category names here once confirmed; live categories from the database
 * are automatically merged and deduplicated with this list.
 */
export const DEFAULT_PRODUCT_CATEGORIES: readonly string[] = [];

export function mergeProductCategories(
  dbCategories: string[],
  customCategories: readonly string[] = DEFAULT_PRODUCT_CATEGORIES
): string[] {
  const seen = new Map<string, string>();
  for (const raw of [...customCategories, ...dbCategories]) {
    const clean = String(raw || '').trim();
    if (!clean) continue;
    const key = clean.toUpperCase();
    if (!seen.has(key)) {
      seen.set(key, clean.toUpperCase());
    }
  }
  return Array.from(seen.values()).sort((a, b) => a.localeCompare(b));
}
