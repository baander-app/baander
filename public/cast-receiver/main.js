import { BaanderCastReceiver, DEFAULT_CAST_NAMESPACE } from './receiver.js'

const context = cast.framework.CastReceiverContext.getInstance()
const receiver = new BaanderCastReceiver()
receiver.start(context)

const options = new cast.framework.CastReceiverOptions()
options.customNamespaces = {
  [DEFAULT_CAST_NAMESPACE]: cast.framework.system?.MessageType?.STRING ?? 'STRING',
}
options.disableIdleTimeout = true
context.start(options)

globalThis.baanderReceiver = receiver
