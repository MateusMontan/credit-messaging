import { idempotencyKey } from '../src/redis-idempotency.store';

describe('idempotencyKey', () => {
  it('usa o mesmo formato do consumer PHP', () => {
    expect(idempotencyKey('audit', 'abc')).toBe('idempotency:audit:abc');
  });
});
