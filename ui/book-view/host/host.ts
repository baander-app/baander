import { BookView, type BookCommand, type BookEvent } from '../src/index.ts'

/** What an app puts into the page to hear the events, each as JSON. */
interface Bridge {
  postMessage(message: string): void
  /** An app that answers through the bridge sends commands here. */
  onmessage?: ((event: { readonly data: string }) => void) | null
}

declare global {
  interface Window {
    /** The bridge of an app that can put it here before the page runs, as Android's WebView does. */
    baanderBookBridge?: Bridge
    baanderBook: {
      /** Takes a command, or its JSON. */
      send(command: BookCommand | string): void
      /** Takes the bridge of an app that has it later. What has happened until then is told at once. */
      connect(bridge: Bridge): void
    }
  }
}

const waiting: string[] = []
let bridge: Bridge | null = null

function tell(event: BookEvent): void {
  const message = JSON.stringify(event)
  if (bridge) bridge.postMessage(message)
  else waiting.push(message)
}

const element = document.createElement('main')
Object.assign(document.documentElement.style, { height: '100%' })
Object.assign(document.body.style, { height: '100%', margin: '0', overflow: 'hidden', background: 'transparent' })
Object.assign(element.style, { height: '100%', outline: 'none' })
document.body.prepend(element)
const view = new BookView(element, tell)

window.baanderBook = {
  send: command => view.send(typeof command === 'string' ? JSON.parse(command) as BookCommand : command),
  connect: next => {
    bridge = next
    bridge.onmessage = ({ data }) => window.baanderBook.send(data)
    waiting.splice(0).forEach(message => next.postMessage(message))
  },
}
if (window.baanderBookBridge) window.baanderBook.connect(window.baanderBookBridge)
