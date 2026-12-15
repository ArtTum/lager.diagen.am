const normalize = (value) => String(value ?? '').normalize('NFKD').replace(/\p{M}/gu, '').toLocaleLowerCase();

export function searchTerms(query) {
    return normalize(query).trim().split(/\s+/).filter(Boolean);
}

export function matchesSearch(value, terms) {
    const text = normalize(value);
    return terms.every((term) => text.includes(term));
}
