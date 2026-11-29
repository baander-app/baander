import { expect, test } from '@playwright/test'

test('browser recovery claims are atomic across tabs and remain bound to their first account', async ({ browser, baseURL }) => {
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, serviceWorkers: 'block' })
  try {
    const first = await context.newPage()
    const second = await context.newPage()
    await Promise.all([first.goto('/login'), second.goto('/login')])
    const source = {
      bands: JSON.stringify({ state: { bands: [-4, 0, 0, 0, 0, 0, 0, 0, 0, 0], enabled: false }, version: 1 }),
      processing: JSON.stringify({ state: { masterGain: -3 }, version: 1 }),
    }
    await first.evaluate(original => {
      localStorage.setItem('baander-eq-bands', original.bands)
      localStorage.setItem('baander-eq-processing', original.processing)
    }, source)

    const claims = await Promise.all([first, second].map((page, index) => page.evaluate(async ({ original, name }) => {
      const path = '/src/features/equalizer/eq-recovery.ts'
      const recovery = await import(/* @vite-ignore */ path)
      return recovery.claimRecovery('listener-one', original, name)
    }, { original: source, name: index ? 'Second tab' : 'First tab' })))
    expect(claims[0]).toEqual(claims[1])
    expect(claims[0].payload).toMatchObject({ enabled: false, masterGain: -3, bands: [{ gain: -4, q: 0.7 }, ...Array.from({ length: 9 }, () => ({ gain: 0, q: 0.7 }))] })

    await second.reload()
    const retry = await second.evaluate(async original => {
      const path = '/src/features/equalizer/eq-recovery.ts'
      const recovery = await import(/* @vite-ignore */ path)
      return recovery.claimRecovery('listener-one', original, 'A different retry name')
    }, source)
    expect(retry).toEqual(claims[0])

    const foreign = await second.evaluate(async original => {
      const path = '/src/features/equalizer/eq-recovery.ts'
      const recovery = await import(/* @vite-ignore */ path)
      const offer = await recovery.recoveryFor('listener-two', original)
      let error = ''
      try { await recovery.claimRecovery('listener-two', original, 'Other listener') } catch (caught) { error = String(caught) }
      await recovery.finishRecovery('listener-two', original, 'wrong-key')
      return { offer, error, originalOffer: await recovery.recoveryFor('listener-one', original) }
    }, source)
    expect(foreign.offer).toBeNull()
    expect(foreign.error).toContain('no longer available')
    expect(foreign.originalOffer.accepted).toEqual(claims[0])

    await first.evaluate(async ({ original, key }) => {
      const path = '/src/features/equalizer/eq-recovery.ts'
      const recovery = await import(/* @vite-ignore */ path)
      await recovery.finishRecovery('listener-one', original, key)
    }, { original: source, key: claims[0].key })
    expect(await second.evaluate(async original => {
      const path = '/src/features/equalizer/eq-recovery.ts'
      return (await import(/* @vite-ignore */ path)).recoveryFor('listener-one', original)
    }, source)).toBeNull()
    expect(await first.evaluate(() => ({ bands: localStorage.getItem('baander-eq-bands'), processing: localStorage.getItem('baander-eq-processing') }))).toEqual(source)
  } finally {
    await context.close()
  }
})

test('browser recovery decline is account-specific and definitive refusal permits a new claim', async ({ browser, baseURL }) => {
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, serviceWorkers: 'block' })
  try {
    const page = await context.newPage()
    await page.goto('/login')
    const result = await page.evaluate(async () => {
      const path = '/src/features/equalizer/eq-recovery.ts'
      const recovery = await import(/* @vite-ignore */ path)
      const source = { bands: JSON.stringify({ state: { enabled: false }, version: 3 }), processing: null }
      await recovery.dismissRecovery('listener-one', source)
      const dismissed = await recovery.recoveryFor('listener-one', source)
      const second = await recovery.claimRecovery('listener-two', source, 'Rejected name')
      await recovery.releaseRefusedRecovery('listener-two', source, second.key)
      const renamed = await recovery.claimRecovery('listener-two', source, 'Available name')
      return { dismissed, second, renamed }
    })
    expect(result.dismissed).toBeNull()
    expect(result.renamed.name).toBe('Available name')
    expect(result.renamed.key).not.toBe(result.second.key)
    expect(result.renamed.payload).toEqual(result.second.payload)
  } finally {
    await context.close()
  }
})
