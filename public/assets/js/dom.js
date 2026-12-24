// Shorthands for elements known by their identifier.

export function show(id) { document.getElementById(id).classList.remove('hidden'); }
export function hide(id) { document.getElementById(id).classList.add('hidden'); }
export function setText(id, text) { document.getElementById(id).textContent = text; }
