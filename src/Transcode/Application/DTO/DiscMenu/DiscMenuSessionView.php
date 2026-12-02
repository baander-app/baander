<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * A session as its player sees it; the owner and the playback client that opened it key it.
 *
 * @phpstan-import-type PresentationDocument from DiscMenuState
 * @phpstan-import-type ButtonDocument from DiscMenuState
 * @phpstan-import-type TitleDocument from DiscMenuState
 */
final readonly class DiscMenuSessionView
{
    public function __construct(
        public Uuid $id,
        public Uuid $ownerId,
        public Uuid $clientId,
        public PublicId $videoPublicId,
        public DiscMenuStatus $status,
        public int $revision,
        public DiscMenuState $state,
    ) {
    }

    /**
     * What the player receives, over HTTP and pushed on its WebSocket alike. An overlay's action
     * image is named by its API path.
     *
     * @return array{
     *     id: string,
     *     status: string,
     *     revision: int,
     *     presentations: list<PresentationDocument>,
     *     overlay: array{revision: int, presentation: int, button: int, buttons: list<ButtonDocument>, width: int, height: int, popup: bool, actionUrl: string|null}|null,
     *     title: TitleDocument|null,
     *     error: string|null
     * }
     */
    public function toArray(): array
    {
        $state = $this->state->toArray();
        $overlay = $state['overlay'];

        return [
            'id' => $this->id->toString(),
            'status' => $this->status->value,
            'revision' => $this->revision,
            'presentations' => $state['presentations'],
            'overlay' => $overlay === null ? null : [
                'revision' => $overlay['revision'],
                'presentation' => $overlay['presentation'],
                'button' => $overlay['button'],
                'buttons' => $overlay['buttons'],
                'width' => $overlay['width'],
                'height' => $overlay['height'],
                'popup' => $overlay['popup'],
                'actionUrl' => $overlay['action']
                    ? sprintf('/api/disc-menus/%s/overlays/%d/action', $this->id->toString(), $overlay['revision'])
                    : null,
            ],
            'title' => $state['title'],
            'error' => $state['error'],
        ];
    }
}
