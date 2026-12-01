/** Traduit la règle du serveur (« minlength: 8; required: upper; required: lower; required: digit ») en une phrase courte. */
export function passwordHint(rules: string): string {
    const min = /minlength:\s*(\d+)/.exec(rules)?.[1] ?? "8";
    const needs = [
        /required:\s*upper/.test(rules) && "une majuscule",
        // Sans majuscule exigée, la règle du serveur est « lettres » (majuscules ou minuscules)
        /required:\s*lower/.test(rules) &&
            (/required:\s*upper/.test(rules) ? "une minuscule" : "des lettres"),
        /required:\s*digit/.test(rules) &&
            (/required:\s*upper/.test(rules) ? "un chiffre" : "des chiffres"),
        /required:\s*special/.test(rules) && "un symbole",
    ].filter(Boolean) as string[];

    if (needs.length === 0) return `${min} caractères minimum.`;
    const list =
        needs.length > 1
            ? `${needs.slice(0, -1).join(", ")} et ${needs[needs.length - 1]}`
            : needs[0];
    return `${min} caractères minimum, avec ${list}.`;
}
