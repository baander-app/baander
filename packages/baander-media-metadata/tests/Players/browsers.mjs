/**
 * Lets one browser play each file from each place and sends what it plays to the server of `measure.php`. The sound goes
 * through Web Audio with the volume at zero, so nothing is heard.
 *
 *   node browsers.mjs <chromium|firefox|webkit> <address> <files, comma-separated> <places, comma-separated>
 */
import { createRequire } from 'node:module'

const web = createRequire(new URL('../../../../ui/web/package.json', import.meta.url))
const [name, address, files, places] = process.argv.slice(2)
const browser = await web('@playwright/test')[name].launch({
  args: name === 'chromium' ? ['--mute-audio', '--autoplay-policy=no-user-gesture-required'] : [],
  firefoxUserPrefs: { 'media.autoplay.default': 0, 'media.autoplay.blocking_policy': 0 },
})

const listen = async ({ player, file, place }) => {
  const happens = (target, event) => new Promise((resolve, reject) => {
    target.addEventListener(event, resolve, { once: true })
    target.addEventListener('error', () => reject(new Error(target.error.message)), { once: true })
    setTimeout(() => reject(new Error(`no ${event} within 30 s`)), 30_000)
  })
  const context = new AudioContext()
  const audio = new Audio(`/${file}`)
  const tap = context.createScriptProcessor(16384, 1, 1)
  const silent = context.createGain()
  silent.gain.value = 0
  context.createMediaElementSource(audio).connect(tap).connect(silent).connect(context.destination)
  await happens(audio, 'loadedmetadata')
  const length = audio.duration
  audio.currentTime = place
  await happens(audio, 'seeked')
  await context.resume()
  const blocks = []
  tap.onaudioprocess = event => blocks.push(event.inputBuffer.getChannelData(0).slice())
  await audio.play()
  await new Promise(resolve => setTimeout(resolve, 4500))
  audio.pause()
  await fetch(`/${player}~${file}~${place}~${context.sampleRate}~${length}`, { method: 'POST', body: new Blob(blocks) })
  await context.close()
}

try {
  for (const file of files.split(',')) {
    await Promise.all(places.split(',').map(async place => {
      const page = await browser.newPage()
      try {
        await page.goto(address)
        await page.click('button')
        await page.evaluate(listen, { player: name, file, place: Number(place) })
      } catch (error) {
        console.error(`${name} ${file} ${place}: ${error.message.split('\n')[0]}`)
      } finally {
        await page.close()
      }
    }))
  }
} finally {
  await browser.close()
}
