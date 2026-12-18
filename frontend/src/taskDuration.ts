export const durationPresets = [15, 30, 60, 120, 240]
export const maxDurationMinutes = 2147483647
type DurationInput = { minutes: number | null; overLimit: 'hours' | 'duration' | null }
const invalidDuration: DurationInput = { minutes: null, overLimit: null }

export function inspectDuration(input: string): DurationInput {
  const value = input.trim().toLowerCase()
  if (!value || value.length > 80) return invalidDuration
  const decimal = /^([0-9]{1,10})(?:[,.]([0-9]{1,9}))?$/.exec(value)
  const clock = /^([0-9]{1,9}):([0-5][0-9])$/.exec(value)
  const units = /^(?:([0-9]{1,9})\s*(?:ч(?:ас(?:а|ов)?)?|h)\s*)?(?:([0-9]{1,10})\s*(?:м(?:ин(?:ут(?:а|ы)?)?)?|m))?$/.exec(value)
  let minutes: number
  if (decimal) {
    const fraction = decimal[2] ?? ''
    const scaled = Number(fraction) * 60
    const scale = 10 ** fraction.length
    minutes = Number(decimal[1]) * 60 + scaled / scale
    if (minutes > maxDurationMinutes) return { minutes: null, overLimit: 'hours' }
    if (scaled % scale) return invalidDuration
  } else if (clock) {
    minutes = Number(clock[1]) * 60 + Number(clock[2])
  } else if (units) {
    minutes = Number(units[1] ?? 0) * 60 + Number(units[2] ?? 0)
  } else {
    return invalidDuration
  }
  return minutes > maxDurationMinutes ? { minutes: null, overLimit: 'duration' } : { minutes, overLimit: null }
}

export function parseDuration(input: string): number | null {
  return inspectDuration(input).minutes
}

export function formatDuration(minutes: number): string {
  const hours = Math.floor(minutes / 60)
  const remainder = minutes % 60
  return hours && remainder ? hours + ' ч ' + remainder + ' мин' : hours ? hours + ' ч' : remainder + ' мин'
}

export function minuteAlternative(input: string): number | null {
  const value = input.trim()
  const minutes = Number(value)
  return /^[0-9]{1,10}$/.test(value) && minutes >= 60 && minutes <= maxDurationMinutes ? minutes : null
}
