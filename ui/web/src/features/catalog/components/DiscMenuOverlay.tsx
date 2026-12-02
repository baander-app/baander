import styled from 'styled-components'
import {
  useEffect,
  useEffectEvent,
  useRef,
  useState,
  type MouseEvent,
  type RefObject
} from 'react'
import { Dialog as DialogPrimitive } from 'radix-ui'
import {
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  ChevronUp,
  CircleDot,
  Play,
  SkipForward,
  Volume2,
  X,
  type LucideIcon
} from 'lucide-react'
import { Button } from '@/shared/components/ui/button'
import { Dialog } from '@/shared/components/ui/dialog'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import type {
  DiscMenuKey,
  DiscMenuPresentation
} from '../api/disc-menu-api'
import type { DiscMenuControls } from '../hooks/use-disc-menu-session'
import type { DiscMenuHighlight, DiscMenuPicture, DiscMenuView } from '../services/disc-menu-session'
import { CinemaButton } from './CinemaControls'

const Overlay = styled(DialogPrimitive.Content)`
  position: fixed;
  inset: 0;
  z-index: 50;
  display: flex;
  flex-direction: column;
  background: black;
  color: var(--color-foreground);
  outline: none;
  overflow: hidden;
`
const Header = styled.header`
  flex-shrink: 0;
  display: flex;
  align-items: center;
  gap: var(--space-md);
  background: var(--color-card);
  border-bottom: 1px solid var(--color-border);
  padding: var(--space-sm) var(--space-md);
`
const Heading = styled.div`
  display: flex;
  flex-direction: column;
  min-width: 0;
  span {
    ${textRole('caption')}
    color: var(--color-muted-foreground);
  }
`
const MovieTitle = styled(ContentText)`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
`
const Stage = styled.div`
  position: relative;
  display: flex;
  flex: 1;
  min-width: 0;
  min-height: 0;
  align-items: center;
  justify-content: center;
  container-type: size;
  [role='status'] {
    padding: var(--space-lg);
    ${textRole('body')}
    color: var(--color-muted-foreground);
  }
`
const Frame = styled.div<{ $ratio: number }>`
  position: relative;
  aspect-ratio: ${({ $ratio }) => $ratio};
  width: min(100cqw, ${({ $ratio }) => $ratio} * 100cqh);
  video,
  img {
    position: absolute;
    inset: 0;
    display: block;
    width: 100%;
    height: 100%;
    object-fit: fill;
  }
  img {
    pointer-events: none;
  }
`
const Panel = styled.section`
  display: grid;
  gap: var(--space-md);
  max-width: min(32rem, calc(100vw - 2rem));
  padding: var(--space-lg);
  border-radius: var(--radius-lg);
  background: var(--color-card);
  p {
    ${textRole('body')}
    margin: 0;
    color: var(--color-foreground);
  }
`
const FailurePanel = styled(Panel)`
  p {
    color: var(--color-destructive);
  }
`
const Controls = styled.footer`
  flex-shrink: 0;
  display: grid;
  justify-items: center;
  gap: var(--space-md);
  padding: var(--space-md);
  > p {
    ${textRole('caption')}
    margin: 0;
    color: var(--color-foreground);
  }
`
const Row = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: var(--space-md);
  &:empty {
    display: none;
  }
`
const DirectionPad = styled.div`
  display: none;
  grid-template-areas:
    '. up .'
    'left select right'
    '. down .';
  gap: var(--space-md);
  @media (any-pointer: coarse) {
    display: grid;
  }
  [data-direction='up'] {
    grid-area: up;
  }
  [data-direction='left'] {
    grid-area: left;
  }
  [data-direction='enter'] {
    grid-area: select;
  }
  [data-direction='right'] {
    grid-area: right;
  }
  [data-direction='down'] {
    grid-area: down;
  }
`

const ASPECT_RATIOS: Readonly<Record<DiscMenuPresentation['aspect'], number>> = {
  '4:3': 4 / 3,
  '16:9': 16 / 9
}

const MENU_KEYS: ReadonlyMap<string, DiscMenuKey> = new Map([
  ['ArrowUp', 'up'],
  ['ArrowDown', 'down'],
  ['ArrowLeft', 'left'],
  ['ArrowRight', 'right'],
  ['Enter', 'enter'],
  [' ', 'enter']
])

const DIRECTION_BUTTONS = [
  { key: 'up', label: 'Up', icon: ChevronUp },
  { key: 'left', label: 'Left', icon: ChevronLeft },
  { key: 'enter', label: 'Select', icon: CircleDot },
  { key: 'right', label: 'Right', icon: ChevronRight },
  { key: 'down', label: 'Down', icon: ChevronDown }
] as const satisfies readonly { key: DiscMenuKey; label: string; icon: LucideIcon }[]

export interface DiscMenuOverlayProps {
  open: boolean
  title: string
  /** The disc menu session this overlay shows; it lives on while a title it started plays. */
  view: DiscMenuView
  controls: DiscMenuControls
  /** The viewer closes the disc menu, which ends its session. */
  onClose: () => void
  /** Offered beside a menu failure; called after onClose. */
  onPlayFeature?: () => void
  /**
   * Where the viewer left the title the menu started, for a return to the menu while the disc is
   * on that title; the title's start when not given.
   */
  titleSeconds?: number
}

export function DiscMenuOverlay({ open, ...props }: DiscMenuOverlayProps) {
  if (!open) {
    return null
  }

  return <DiscMenuDialog {...props} />
}

/** Maps a pixel offset across the display box onto a coded frame coordinate. */
function codedCoordinate(offset: number, extent: number, size: number): number {
  return Math.min(size - 1, Math.max(0, Math.floor((offset / extent) * size)))
}

/** The coded size a frame shows: a presentation's, or the overlay's own for a plane without one. */
interface CodedSize {
  width: number
  height: number
}

function framePoint(event: MouseEvent<HTMLElement>, size: CodedSize) {
  const box = event.currentTarget.getBoundingClientRect()

  if (box.width <= 0 || box.height <= 0) {
    return null
  }

  return {
    x: codedCoordinate(event.clientX - box.left, box.width, size.width),
    y: codedCoordinate(event.clientY - box.top, box.height, size.height)
  }
}

/** Shows a blob through an object URL that lives exactly as long as the element shows it. */
function useBlobSource(ref: RefObject<HTMLImageElement | HTMLVideoElement | null>, blob: Blob) {
  useEffect(() => {
    const element = ref.current

    if (!element) {
      return
    }

    const url = URL.createObjectURL(blob)
    element.src = url

    return () => URL.revokeObjectURL(url)
  }, [ref, blob])
}

interface DiscMenuVideoProps {
  videoRef: RefObject<HTMLVideoElement | null>
  picture: DiscMenuPicture
  muted: boolean
  onEnded: (sequence: number) => void
  onAutoplayMuted: () => void
  onFailure: () => void
}

function DiscMenuVideo({
  videoRef,
  picture,
  muted,
  onEnded,
  onAutoplayMuted,
  onFailure
}: DiscMenuVideoProps) {
  const { blob, presentation } = picture
  const reportAutoplayMuted = useEffectEvent(onAutoplayMuted)

  useBlobSource(videoRef, blob)
  useEffect(() => {
    const element = videoRef.current

    if (!element) {
      return
    }

    element.play().catch((reason: unknown) => {
      // AbortError means a newer source replaced this one; a decoding failure also raises the
      // element's error event, which reports it.
      if (!(reason instanceof DOMException) || reason.name !== 'NotAllowedError') {
        return
      }

      element.muted = true
      reportAutoplayMuted()
      // A refused muted start leaves the video paused until Unmute starts it.
      return element.play().catch(() => undefined)
    })
  }, [videoRef, blob])

  return (
    <video
      ref={videoRef}
      muted={muted}
      loop={presentation.mode === 'loop'}
      playsInline
      onEnded={() => onEnded(presentation.sequence)}
      onError={onFailure}
    />
  )
}

/** The activated image of a highlight while its button was just activated, otherwise the selected one. */
function highlightImage(highlight: DiscMenuHighlight, activated: number | null): Blob {
  return activated === highlight.overlay.revision && highlight.action ? highlight.action : highlight.blob
}

function DiscMenuHighlightImage({ blob }: { blob: Blob }) {
  const ref = useRef<HTMLImageElement>(null)

  useBlobSource(ref, blob)

  return <img ref={ref} alt="" aria-hidden />
}

function DiscMenuDialog({
  title,
  view,
  controls,
  onClose,
  onPlayFeature,
  titleSeconds
}: Omit<DiscMenuOverlayProps, 'open'>) {
  const overlayRef = useRef<HTMLDivElement>(null)
  const videoRef = useRef<HTMLVideoElement>(null)
  const restoreFocus = useRef<HTMLElement | null>(null)
  const [mutedByPolicy, setMutedByPolicy] = useState(false)
  const { session, picture, highlight, failure } = view
  const sequence = picture?.presentation.sequence
  const shownHighlight =
    highlight &&
    sequence !== undefined &&
    highlight.overlay.presentation === sequence &&
    session?.overlay?.presentation === sequence
      ? highlight
      : null
  // A menu plane without a presentation, such as a BD-J menu drawn without a playlist.
  const plane =
    !picture &&
    highlight?.overlay.presentation === 0 &&
    !highlight.overlay.popup &&
    highlight.overlay.width > 0 &&
    highlight.overlay.height > 0 &&
    session?.overlay?.revision === highlight.overlay.revision
      ? highlight
      : null
  const accepting = session?.status === 'menu' && !failure
  // The disc is still on a title it started: the title did not start here, or a menu call from it failed.
  const leftOnTitle = session?.status === 'content' && !view.callingMenu
  const point = (size: CodedSize, act: (x: number, y: number) => void) => (event: MouseEvent<HTMLElement>) => {
    const coded = framePoint(event, size)

    if (coded) {
      act(coded.x, coded.y)
    }
  }

  const close = () => {
    controls.close()
    onClose()
  }
  const playFeature = () => {
    close()
    onPlayFeature?.()
  }
  const returnToMenu = () => {
    controls.returnToMenu(titleSeconds ?? session?.title?.startSeconds ?? 0)
  }
  const unmute = () => {
    const element = videoRef.current

    setMutedByPolicy(false)

    if (!element) {
      return
    }

    element.muted = false

    if (element.paused && !element.ended) {
      // The element's error event reports a source that cannot play.
      element.play().catch(() => undefined)
    }
  }

  return (
    <Dialog open>
      <Overlay
        ref={overlayRef}
        aria-describedby={undefined}
        onOpenAutoFocus={event => {
          restoreFocus.current =
            document.activeElement instanceof HTMLElement ? document.activeElement : null
          event.preventDefault()
          overlayRef.current?.focus()
        }}
        onCloseAutoFocus={event => {
          event.preventDefault()
          restoreFocus.current?.focus()
        }}
        onEscapeKeyDown={event => {
          event.preventDefault()
          close()
        }}
        onPointerDownOutside={event => event.preventDefault()}
        onInteractOutside={event => event.preventDefault()}
        onKeyDown={event => {
          const key = MENU_KEYS.get(event.key)

          if (!key || event.altKey || event.ctrlKey || event.metaKey) {
            return
          }

          if (key === 'enter' && event.target instanceof Element && event.target.closest('button')) {
            return
          }

          event.preventDefault()
          controls.key(key)
        }}
      >
        <Header>
          <CinemaButton label="Close disc menu" onClick={close}>
            <X size={20} />
          </CinemaButton>
          <Heading>
            <DialogPrimitive.Title asChild>
              <MovieTitle textRole="body" text={title} />
            </DialogPrimitive.Title>
            <span>Disc menu</span>
          </Heading>
        </Header>
        <Stage>
          {failure ? (
            <FailurePanel aria-label="Disc menu unavailable">
              <p role="alert">{failure}</p>
              <Row>
                {onPlayFeature ? (
                  <Button onClick={playFeature}>
                    <Play size={16} />
                    Play
                  </Button>
                ) : null}
                <Button variant="ghost" onClick={close}>
                  Close
                </Button>
              </Row>
            </FailurePanel>
          ) : picture ? (
            <Frame
              $ratio={ASPECT_RATIOS[picture.presentation.aspect]}
              onPointerMove={shownHighlight ? point(picture.presentation, controls.pointTo) : undefined}
              onClick={shownHighlight ? point(picture.presentation, controls.activate) : undefined}
            >
              <DiscMenuVideo
                videoRef={videoRef}
                picture={picture}
                muted={mutedByPolicy}
                onEnded={controls.ended}
                onAutoplayMuted={() => setMutedByPolicy(true)}
                onFailure={controls.failPlayback}
              />
              {shownHighlight ? <DiscMenuHighlightImage blob={highlightImage(shownHighlight, view.activated)} /> : null}
            </Frame>
          ) : plane ? (
            <Frame
              $ratio={plane.overlay.width / plane.overlay.height}
              data-plane
              onPointerMove={point(plane.overlay, controls.pointTo)}
              onClick={point(plane.overlay, controls.activate)}
            >
              <DiscMenuHighlightImage blob={highlightImage(plane, view.activated)} />
            </Frame>
          ) : leftOnTitle ? (
            <Panel aria-label="Disc title">
              <p>The disc is on a title, not its menu.</p>
              <Row>
                <Button onClick={returnToMenu}>Return to menu</Button>
                <Button variant="ghost" onClick={close}>
                  Close
                </Button>
              </Row>
            </Panel>
          ) : (
            <span role="status">Preparing the disc menu…</span>
          )}
        </Stage>
        {failure ? null : (
          <Controls>
            {view.notice ? <p role="status">{view.notice}</p> : null}
            <Row>
              {view.canSkip ? (
                <Button variant="secondary" onClick={controls.skipToMenu}>
                  <SkipForward size={16} />
                  Skip to menu
                </Button>
              ) : null}
              {mutedByPolicy ? (
                <Button variant="secondary" onClick={unmute}>
                  <Volume2 size={16} />
                  Unmute
                </Button>
              ) : null}
            </Row>
            <DirectionPad role="group" aria-label="Menu navigation">
              {DIRECTION_BUTTONS.map(({ key, label, icon: Icon }) => (
                <CinemaButton
                  key={key}
                  label={label}
                  data-direction={key}
                  disabled={!accepting}
                  onClick={() => controls.key(key)}
                >
                  <Icon size={20} />
                </CinemaButton>
              ))}
            </DirectionPad>
          </Controls>
        )}
      </Overlay>
    </Dialog>
  )
}
