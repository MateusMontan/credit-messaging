/**
 * Atraso sorteado entre a metade e o total, para mensagens que falham juntas
 * nao voltarem juntas. Mantem a unidade do valor recebido (s ou ms), inteiro.
 */
export function jitter(delay: number, random: () => number = Math.random): number {
  return delay - Math.floor(random() * (Math.floor(delay / 2) + 1));
}
