// Product → Create / Edit: the SubCategory list follows the chosen Category (Brian, 2026-12-07).
// Server twin: App\Support\ProductSubCategory, which refuses a CHANGE into a mismatched pair.

// One option per sub-category, carrying the id of the Category it belongs to.
export function toSubCategoryOptions(categories) {
  return categories.map(category => ({
    id: category.id,
    name: category.name,
    full_name: category.name,
    group_id: category.category_group_id?.id ?? null,
    group_name: category.category_group_id?.name ?? null,
  }));
}

// The sub-categories of the chosen Category; none until a Category is chosen. A saved pair from
// before this rule that does not match stays listed, so opening the page never hides or drops it.
export function subCategoriesFor(options, category, current) {
  const groupId = category?.id ?? null;
  const list = groupId ? options.filter(option => option.group_id === groupId) : [];
  if (current?.id && !list.some(option => option.id === current.id)) {
    return [current, ...list];
  }
  return list;
}

// True when the chosen sub-category belongs to another Category (only a saved pair can be).
export function subCategoryMismatch(category, current) {
  return !!(category?.id && current?.id && current.group_id !== category.id);
}

// For the save payload: a field never set stays out (the server keeps what it has), a cleared one
// is sent as null so it is really cleared.
export function selectedId(value) {
  if (value === undefined) return undefined;
  return value?.id ?? null;
}
