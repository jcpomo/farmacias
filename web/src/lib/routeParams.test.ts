import { parseId } from './routeParams'

describe('parseId', () => {
  it.each([
    ['12', 12],
    ['0', null],
    ['012', null],
    ['abc', null],
    ['1e3', null],
    ['-4', null],
  ])('%s → %s', (value, expected) => {
    expect(parseId(value)).toBe(expected)
  })
})
