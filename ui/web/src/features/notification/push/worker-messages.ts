/** Sent by the service worker to the window that shall open a message. A reply on its port confirms it. */
export interface OpenMessageRequest {
  type: 'SW_OPEN_MESSAGE'
  path: string
  /** After this moment the worker has opened another window, so a page that was frozen stays where it is. */
  until: number
}

export interface OpenMessageReply {
  type: 'SW_MESSAGE_OPENED'
}
