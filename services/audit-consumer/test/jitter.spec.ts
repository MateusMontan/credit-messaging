import { jitter } from '../src/jitter';

describe('jitter', () => {
  it('fica entre a metade e o atraso cheio', () => {
    expect(jitter(8000, () => 0)).toBe(8000);
    expect(jitter(8000, () => 0.5)).toBe(6000);
    expect(jitter(8000, () => 0.999999)).toBe(4000);
  });

  it('nao zera um atraso de 1 segundo', () => {
    expect(jitter(1, () => 0.999999)).toBe(1);
  });
});
