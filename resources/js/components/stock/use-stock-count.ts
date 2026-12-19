import { useState } from 'react';

/**
 * Correction de stock : ce qui est compté en rayon, et ce qui est déjà vendu aujourd'hui sans être encore
 * envoyé dans un rapport. Ces ventes ne sortiront du stock qu'à l'envoi : le stock enregistré est donc la
 * somme des deux. `unsent` vaut null quand aucun rapport n'est ouvert pour ce produit.
 *
 * Tant que le comptage n'est pas touché, il suit les ventes indiquées : le stock enregistré ne bouge pas.
 */
export function useStockCount(stock: number, unsent: number | null) {
    const [typed, setCount] = useState<string | null>(null);
    const [sold, setSold] = useState(String(unsent ?? 0));
    const soldUnits = unsent === null ? 0 : Math.max(0, Number(sold) || 0);
    const count = typed ?? String(Math.max(0, stock - soldUnits));

    return {
        count,
        setCount,
        sold,
        setSold,
        soldUnits,
        onShift: unsent !== null,
        total: (Number(count) || 0) + soldUnits,
    };
}
