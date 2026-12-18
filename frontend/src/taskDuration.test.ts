import { describe, expect, it } from 'vitest'
import { formatDuration, inspectDuration, maxDurationMinutes, minuteAlternative, parseDuration } from './taskDuration'

describe('duration input', () => {
  it.each(['1ч 30м', '90м', '1:30', '1,5', '1.5', '1 ч 30 мин'])('parses %s to 90 minutes', input => {
    expect(parseDuration(input)).toBe(90)
  })

  it('distinguishes empty, zero and hours without units', () => {
    expect(parseDuration('')).toBeNull()
    expect(parseDuration('0')).toBe(0)
    expect(parseDuration('90')).toBe(5400)
    expect(minuteAlternative('90')).toBe(90)
    expect(minuteAlternative('90м')).toBeNull()
    expect(formatDuration(1505)).toBe('25 ч 5 мин')
  })

  it('distinguishes limits, syntax and the explicit minutes alternative', () => {
    expect(inspectDuration('35791394')).toEqual({ minutes: 2147483640, overLimit: null })
    expect(inspectDuration('35791394:07').minutes).toBe(maxDurationMinutes)
    expect(inspectDuration('35791394:08').overLimit).toBe('duration')
    expect(inspectDuration('35791395')).toEqual({ minutes: null, overLimit: 'hours' })
    expect(inspectDuration('40000000')).toEqual({ minutes: null, overLimit: 'hours' })
    expect(minuteAlternative('40000000')).toBe(40000000)
    expect(minuteAlternative('2147483647')).toBe(maxDurationMinutes)
    expect(minuteAlternative('2147483648')).toBeNull()
    expect(inspectDuration('2147483647м').minutes).toBe(maxDurationMinutes)
    expect(inspectDuration('2147483648м')).toEqual({ minutes: null, overLimit: 'duration' })
    expect(inspectDuration('1:90')).toEqual({ minutes: null, overLimit: null })
  })

  it.each(['1:60', '-1', '0.01', 'два', '60м 1ч'])('rejects %s', input => {
    expect(parseDuration(input)).toBeNull()
  })
})
