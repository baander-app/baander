/** A command the server had no time for is sent again, and so is a join that nothing answers. */
const REPEAT_AFTER_MS = 1_000
const JOIN_ANSWER_MS = 10_000
const REPEAT_LIMIT = 3

export type PartyMessage = Record<string, unknown>

interface Unanswered {
  message: PartyMessage
  repeats: number
  /** Runs until the message is sent again. */
  timer?: ReturnType<typeof setTimeout>
}

/** The party messages of the open socket that the server has not answered, and when they are sent again. */
export class UnansweredMessages {
  private join: Unanswered | null = null
  private command: Unanswered | null = null
  /** The request IDs of the unanswered commands before the latest one. */
  private readonly earlier = new Set<unknown>()

  private readonly send: (message: PartyMessage) => boolean
  private readonly commandGivenUp: () => void

  /** `commandGivenUp` hears of a dropped command that is not sent again because of a later one. */
  constructor(send: (message: PartyMessage) => boolean, commandGivenUp: () => void) {
    this.send = send
    this.commandGivenUp = commandGivenUp
  }

  sendJoin(message: PartyMessage): boolean {
    if (!this.send(message)) {
      return false
    }
    this.joinAnswered()
    this.join = {
      message,
      repeats: 0,
    }
    this.awaitAnswer(this.join)
    return true
  }

  /** A join that is still sent again names no device from here on, or it would undo a step out. */
  sendCommand(message: PartyMessage & { requestId: string }): boolean {
    if (!this.send(message)) {
      return false
    }
    if (this.join !== null) {
      const join = { ...this.join.message }
      delete join.deviceId
      this.join.message = join
    }
    const previous = this.command
    this.command = {
      message,
      repeats: 0,
    }
    if (previous?.timer !== undefined) {
      clearTimeout(previous.timer)
      this.commandGivenUp()
    } else if (previous !== null) {
      this.earlier.add(previous.message.requestId)
    }
    return true
  }

  joinAnswered(): void {
    clearTimeout(this.join?.timer)
    this.join = null
  }

  /** Every command before the latest one is over as well: the server answers them in turn. */
  commandAnswered(requestId: unknown): void {
    if (this.command?.message.requestId === requestId) {
      this.forgetCommands()
    }
  }

  /**
   * The server dropped the message with this request ID. True when it was a command that is not
   * sent again. Only the latest one is, because an earlier one would undo it.
   */
  commandDropped(requestId: unknown): boolean {
    const command = this.command
    if (command === null || command.message.requestId !== requestId) {
      return this.earlier.delete(requestId)
    }
    if (command.repeats === REPEAT_LIMIT) {
      this.forgetCommands()
      return true
    }
    command.repeats += 1
    command.timer = setTimeout(() => {
      command.timer = undefined
      this.send(command.message)
    }, REPEAT_AFTER_MS)
    return false
  }

  clear(): void {
    this.joinAnswered()
    this.forgetCommands()
  }

  private awaitAnswer(join: Unanswered): void {
    join.timer = setTimeout(() => {
      if (join.repeats === REPEAT_LIMIT) {
        return
      }
      join.repeats += 1
      if (this.send(join.message)) {
        this.awaitAnswer(join)
      }
    }, JOIN_ANSWER_MS)
  }

  private forgetCommands(): void {
    clearTimeout(this.command?.timer)
    this.command = null
    this.earlier.clear()
  }
}
