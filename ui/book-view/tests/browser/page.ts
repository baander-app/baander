import { BookView, type BookCommand, type BookEvent } from '../../src/index.ts'

declare global {
  interface Window {
    view: BookView
    engine: { BookView: typeof BookView }
    send: (command: BookCommand) => void
    events: BookEvent[]
  }
}

window.events = []
window.engine = { BookView }
const element = document.querySelector('main') as HTMLElement
window.view = new BookView(element, event => window.events.push(event))
window.send = command => window.view.send(command)
