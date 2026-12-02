<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

use App\Shared\Domain\Model\PublicId;
use InvalidArgumentException;

/**
 * What a session shows: the presentations since the last authored navigation, the current
 * overlay, the started title and any failure. Stored as one JSON document.
 *
 * @phpstan-type PresentationDocument array{sequence: int, mode: string, aspect: string, width: int, height: int, ready: bool, stillSeconds: float|null}
 * @phpstan-type ButtonDocument array{number: int, x1: int, y1: int, x2: int, y2: int}
 * @phpstan-type OverlayDocument array{revision: int, presentation: int, button: int, buttons: list<ButtonDocument>, action: bool, width: int, height: int, popup: bool}
 * @phpstan-type TitleDocument array{videoPublicId: string, number: int, sequence: int, chapter: int, startSeconds: float, audioStream: int|null, audioLanguage: string|null, subtitleStream: int|null, subtitleLanguage: string|null}
 */
final readonly class DiscMenuState
{
    /** @param list<DiscMenuPresentation> $presentations */
    public function __construct(
        public array $presentations = [],
        public ?DiscMenuOverlay $overlay = null,
        public ?DiscMenuTitle $title = null,
        public ?string $error = null,
    ) {
    }

    /** @return array{presentations: list<PresentationDocument>, overlay: OverlayDocument|null, title: TitleDocument|null, error: string|null} */
    public function toArray(): array
    {
        return [
            'presentations' => array_map(static fn (DiscMenuPresentation $presentation): array => [
                'sequence' => $presentation->sequence,
                'mode' => $presentation->mode,
                'aspect' => $presentation->aspect,
                'width' => $presentation->width,
                'height' => $presentation->height,
                'ready' => $presentation->ready,
                'stillSeconds' => $presentation->stillSeconds,
            ], $this->presentations),
            'overlay' => $this->overlay === null ? null : [
                'revision' => $this->overlay->revision,
                'presentation' => $this->overlay->presentation,
                'button' => $this->overlay->button,
                'buttons' => array_map(static fn (DiscMenuButton $button): array => [
                    'number' => $button->number,
                    'x1' => $button->x1,
                    'y1' => $button->y1,
                    'x2' => $button->x2,
                    'y2' => $button->y2,
                ], $this->overlay->buttons),
                'action' => $this->overlay->action,
                'width' => $this->overlay->width,
                'height' => $this->overlay->height,
                'popup' => $this->overlay->popup,
            ],
            'title' => $this->title === null ? null : [
                'videoPublicId' => $this->title->videoPublicId->toString(),
                'number' => $this->title->number,
                'sequence' => $this->title->sequence,
                'chapter' => $this->title->chapter,
                'startSeconds' => $this->title->startSeconds,
                'audioStream' => $this->title->audioStream,
                'audioLanguage' => $this->title->audioLanguage,
                'subtitleStream' => $this->title->subtitleStream,
                'subtitleLanguage' => $this->title->subtitleLanguage,
            ],
            'error' => $this->error,
        ];
    }

    /** @param array<array-key, mixed> $data a document written by toArray() */
    public static function fromArray(array $data): self
    {
        $presentations = array_map(static function (mixed $item): DiscMenuPresentation {
            if (!is_array($item) || !in_array($item['mode'] ?? null, DiscMenuPresentation::MODES, true)
                || !in_array($item['aspect'] ?? null, DiscMenuPresentation::ASPECTS, true)
            ) {
                throw new InvalidArgumentException('Stored disc menu presentation is invalid.');
            }

            return new DiscMenuPresentation(
                (int) $item['sequence'],
                $item['mode'],
                $item['aspect'],
                (int) $item['width'],
                (int) $item['height'],
                (bool) $item['ready'],
                isset($item['stillSeconds']) ? (float) $item['stillSeconds'] : null,
            );
        }, array_values((array) ($data['presentations'] ?? [])));
        $overlay = is_array($data['overlay'] ?? null) ? new DiscMenuOverlay(
            (int) $data['overlay']['revision'],
            (int) $data['overlay']['presentation'],
            (int) $data['overlay']['button'],
            array_map(static fn (array $button): DiscMenuButton => new DiscMenuButton(
                (int) $button['number'],
                (int) $button['x1'],
                (int) $button['y1'],
                (int) $button['x2'],
                (int) $button['y2'],
            ), array_values((array) $data['overlay']['buttons'])),
            (bool) $data['overlay']['action'],
            (int) $data['overlay']['width'],
            (int) $data['overlay']['height'],
            (bool) $data['overlay']['popup'],
        ) : null;
        $title = is_array($data['title'] ?? null) ? new DiscMenuTitle(
            PublicId::fromString((string) $data['title']['videoPublicId']),
            (int) $data['title']['chapter'],
            (float) $data['title']['startSeconds'],
            isset($data['title']['audioLanguage']) ? (string) $data['title']['audioLanguage'] : null,
            isset($data['title']['subtitleLanguage']) ? (string) $data['title']['subtitleLanguage'] : null,
            (int) $data['title']['number'],
            (int) $data['title']['sequence'],
            isset($data['title']['audioStream']) ? (int) $data['title']['audioStream'] : null,
            isset($data['title']['subtitleStream']) ? (int) $data['title']['subtitleStream'] : null,
        ) : null;

        return new self($presentations, $overlay, $title, isset($data['error']) ? (string) $data['error'] : null);
    }
}
