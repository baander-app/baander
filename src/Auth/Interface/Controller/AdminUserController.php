<?php

declare(strict_types=1);

namespace App\Auth\Interface\Controller;

use App\Auth\Application\Command\User\ChangeEmailCommand;
use App\Auth\Application\Command\User\CreateGuestAccountCommand;
use App\Auth\Application\Command\User\CreateUserCommand;
use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\Command\User\EnableUserCommand;
use App\Auth\Application\Command\User\ExtendGuestAccountCommand;
use App\Auth\Application\Command\User\IssueGuestSetupLinkCommand;
use App\Auth\Application\Command\User\MarkEmailVerifiedCommand;
use App\Auth\Application\Command\User\RenameUserCommand;
use App\Auth\Application\Command\User\ResetUserTotpCommand;
use App\Auth\Application\Command\User\SetUserPasswordCommand;
use App\Auth\Application\Command\User\SetUserRolesCommand;
use App\Auth\Application\DTO\UserPage;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Auth\Application\Port\UserPortInterface;
use App\Auth\Application\Query\User\ListUsersQuery;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Interface\Request\Admin\AdminAssignRolesRequest;
use App\Auth\Interface\Request\Admin\AdminCreateGuestRequest;
use App\Auth\Interface\Request\Admin\AdminCreateUserRequest;
use App\Auth\Interface\Request\Admin\AdminExtendGuestRequest;
use App\Auth\Interface\Request\Admin\AdminResetPasswordRequest;
use App\Auth\Interface\Request\Admin\AdminUpdateUserRequest;
use App\Auth\Interface\Resource\AdminUserResource;
use App\Auth\Interface\Resource\GuestSetupLinkResource;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Attribute\CliCounterpart;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * User administration. Every action dispatches the Application message its `app:user:*`
 * command dispatches; the role checks and `admin.can_*` settings here apply to HTTP only.
 * A handler's not-found, conflict or invalid-input exception reaches ExceptionSubscriber,
 * which answers 404, 409 or 422.
 */
#[OA\Tag(name: 'Admin / Users', description: 'User management for administrators')]
#[Route('/api/admin/users', name: 'admin_users_')]
#[IsGranted('ROLE_ADMIN')]
final class AdminUserController
{
    use ApiResponsesTrait;

    private const string OWN_CREDENTIALS_REFUSAL = 'An administrator cannot change their own email address, password or TOTP through the admin API.';

    public function __construct(
        private readonly UserPortInterface $userService,
        private readonly UserLookup $userLookup,
        private readonly MessageBusInterface $commandBus,
        private readonly Security $security,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/admin/users',
        summary: 'List all users (paginated)',
        parameters: [
            new OA\Parameter(
                name: 'role',
                in: 'query',
                description: 'Filter by role',
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
                ),
            ),
            new OA\Parameter(
                name: 'disabled',
                in: 'query',
                description: 'Filter by disabled status',
                schema: new OA\Schema(type: 'boolean'),
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Results per page',
                schema: new OA\Schema(
                    type: 'integer',
                    minimum: 1,
                    maximum: 100,
                    default: 50,
                ),
            ),
            new OA\Parameter(
                name: 'offset',
                in: 'query',
                description: 'Result offset',
                schema: new OA\Schema(
                    type: 'integer',
                    minimum: 0,
                    default: 0,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Paginated user list',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(ref: AdminUserResource::class),
                            ),
                            'meta' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'total' => new OA\Schema(type: 'integer'),
                                    'limit' => new OA\Schema(type: 'integer'),
                                    'offset' => new OA\Schema(type: 'integer'),
                                ],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid query parameters',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'Forbidden; admins need the admin.can_view_users setting',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('', name: 'list', methods: ['GET'])]
    #[IsGranted('USER_MANAGEMENT_LIST')]
    #[CliCounterpart('app:user:list')]
    public function list(Request $request): JsonResponse
    {
        $role = QueryParameters::optionalChoice($request->query, 'role', ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN']);
        $disabled = QueryParameters::optionalBoolean($request->query, 'disabled');
        $pagination = QueryParameters::pagination($request->query, ListUsersQuery::DEFAULT_LIMIT, ListUsersQuery::MAX_LIMIT);

        $page = $this->dispatch(new ListUsersQuery($role, $disabled, $pagination->limit, $pagination->offset));
        assert($page instanceof UserPage);

        return new JsonResponse([
            'data' => AdminUserResource::collection($page->users),
            'meta' => [
                'total' => $page->total,
                'limit' => $pagination->limit,
                'offset' => $pagination->offset,
            ],
        ]);
    }

    #[OA\Operation\Post(
        path: '/api/admin/users',
        summary: 'Create a new user',
        description: 'Super admins may create any user. Admins may create users with ROLE_USER only, and only while the admin.can_create_users setting is on.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                schema: new OA\Schema(ref: AdminCreateUserRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'User created',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: AdminUserResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'Forbidden',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('', name: 'create', methods: ['POST'])]
    #[CliCounterpart('app:user:create')]
    public function create(
        #[MapRequestPayload]
        AdminCreateUserRequest $request,
    ): JsonResponse {
        // Checked here rather than with #[IsGranted]: the vote needs the requested roles,
        // and the payload is mapped only after #[IsGranted] subjects are resolved.
        if (!$this->security->isGranted('USER_MANAGEMENT_CREATE', $request->roles)) {
            return $this->forbidden('Admins may create users with ROLE_USER only, and only while admin.can_create_users is on.');
        }

        $email = new Email($request->email);

        if ($this->userService->existsWithEmail($email)) {
            return $this->errorResponse('This email address is already in use.', Response::HTTP_CONFLICT);
        }

        // The same use case as app:user:create, so both seed default preferences and announce the user.
        $user = $this->dispatch(new CreateUserCommand(
            email: $email,
            name: $request->name,
            plainPassword: $request->password,
            roles: $request->roles,
        ));

        return $this->successResponse(AdminUserResource::from($user), Response::HTTP_CREATED);
    }

    #[OA\Operation\Patch(
        path: '/api/admin/users/{publicId}',
        summary: 'Update a user',
        description: 'A new email address takes effect at once, counts as verified and replaces a change the user had pending; the previous address is told of the change. The CLI counterparts are app:user:rename and app:user:change-email.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                schema: new OA\Schema(ref: AdminUpdateUserRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'User updated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: AdminUserResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'User not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The request changes the signed-in administrator\'s own email address',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'Email already taken',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'update', methods: ['PATCH'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:rename')]
    public function update(string $publicId, #[MapRequestPayload] AdminUpdateUserRequest $request): JsonResponse
    {
        $publicId = $this->publicIdentifier($publicId);
        $user = null;
        if ($request->email !== null && $this->changesOwnEmail($publicId, $request->email)) {
            return $this->forbidden(self::OWN_CREDENTIALS_REFUSAL);
        }

        // The same use case as `app:user:change-email`: the new address takes effect at once
        // and counts as verified.
        if ($request->email !== null) {
            $user = $this->dispatch(new ChangeEmailCommand($publicId, $request->email));
        }

        // The same use case as `app:user:rename`.
        if ($request->name !== null) {
            $user = $this->dispatch(new RenameUserCommand($publicId, $request->name));
        }

        return $this->successResponse(AdminUserResource::from($user ?? $this->userLookup->byIdentifier($publicId)));
    }

    #[OA\Operation\Delete(
        path: '/api/admin/users/{publicId}',
        summary: 'Delete a user',
        responses: [
            new OA\Response(response: '204', description: 'User deleted'),
            new OA\Response(
                response: '404',
                description: 'User not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The user is the only enabled super admin',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'delete', methods: ['DELETE'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:delete')]
    public function delete(string $publicId): JsonResponse
    {
        $publicId = $this->publicIdentifier($publicId);
        $this->dispatch(new DeleteUserCommand($publicId));

        return $this->noContent();
    }

    #[OA\Operation\Post(
        path: '/api/admin/users/{publicId}/roles',
        summary: 'Assign roles to a user',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                schema: new OA\Schema(ref: AdminAssignRolesRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Roles assigned',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: AdminUserResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'User not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The user is the only enabled super admin',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/roles', name: 'assign_roles', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:roles')]
    public function assignRoles(string $publicId, #[MapRequestPayload] AdminAssignRolesRequest $request): JsonResponse
    {
        $publicId = $this->publicIdentifier($publicId);
        $user = $this->dispatch(new SetUserRolesCommand($publicId, array_values($request->roles)));

        return $this->successResponse(AdminUserResource::from($user));
    }

    #[OA\Operation\Post(
        path: '/api/admin/users/{publicId}/reset-password',
        summary: 'Reset a user password',
        description: 'Sets the password and signs the user out of every session.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                schema: new OA\Schema(ref: AdminResetPasswordRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Password reset',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'message' => new OA\Schema(type: 'string'),
                                ],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The target is the signed-in administrator',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'User not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/reset-password', name: 'reset_password', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:reset-password')]
    public function resetPassword(string $publicId, #[MapRequestPayload] AdminResetPasswordRequest $request): JsonResponse
    {
        $publicId = $this->publicIdentifier($publicId);
        if ($this->isSignedInUser($publicId)) {
            return $this->forbidden(self::OWN_CREDENTIALS_REFUSAL);
        }
        // The same use case as `app:user:reset-password`: it also signs the user out everywhere.
        $this->dispatch(new SetUserPasswordCommand($publicId, $request->password));

        return $this->successResponse(['message' => 'Password reset successfully.']);
    }

    #[OA\Operation\Post(
        path: '/api/admin/users/{publicId}/reset-totp',
        summary: 'Turn off a user\'s TOTP',
        description: 'Removes the stored TOTP secret without reading it and signs the user out of every session, so they sign in with their password alone.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'TOTP is off',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: AdminUserResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The target is the signed-in administrator',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'User not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The user has no TOTP to reset',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/reset-totp', name: 'reset_totp', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:reset-totp')]
    public function resetTotp(string $publicId): JsonResponse
    {
        $publicId = $this->publicIdentifier($publicId);
        // An administrator's own TOTP goes off only with step-up, through POST /api/auth/totp/disable.
        if ($this->isSignedInUser($publicId)) {
            return $this->forbidden(self::OWN_CREDENTIALS_REFUSAL);
        }
        // The same use case as `app:user:reset-totp`: it also signs the user out everywhere.
        $user = $this->dispatch(new ResetUserTotpCommand($publicId));

        return $this->successResponse(AdminUserResource::from($user));
    }

    #[OA\Operation\Post(
        path: '/api/admin/users/{publicId}/verify-email',
        summary: 'Mark a user\'s email address verified',
        description: 'Marks the current address verified, as redeeming its verification link would; a verified address stays as it is. A pending email change is left alone. The CLI counterpart is app:user:mark-email-verified.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'The address is verified',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: AdminUserResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'User not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/verify-email', name: 'verify_email', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:mark-email-verified')]
    public function verifyEmail(string $publicId): JsonResponse
    {
        $publicId = $this->publicIdentifier($publicId);
        $user = $this->dispatch(new MarkEmailVerifiedCommand($publicId));

        return $this->successResponse(AdminUserResource::from($user));
    }

    #[OA\Operation\Post(
        path: '/api/admin/users/{publicId}/disable',
        summary: 'Disable a user',
        responses: [
            new OA\Response(
                response: '200',
                description: 'User disabled',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: AdminUserResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'User not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The user is the only enabled super admin',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/disable', name: 'disable', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:disable')]
    public function disable(string $publicId): JsonResponse
    {
        $publicId = $this->publicIdentifier($publicId);
        // The same use case as `app:user:disable`: it also ends the user's sessions, and
        // disabling a disabled user succeeds without change.
        $user = $this->dispatch(new DisableUserCommand($publicId));

        return $this->successResponse(AdminUserResource::from($user));
    }

    #[OA\Operation\Post(
        path: '/api/admin/users/guests',
        summary: 'Create a guest account',
        description: 'Creates a verified account with ROLE_USER only and no email address or password, grants it the named libraries, and returns its setup link. The friend opens the link to choose a passkey or a password. The account is disabled when its expiry passes.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                schema: new OA\Schema(ref: AdminCreateGuestRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'Guest account created',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: GuestSetupLinkResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The signed-in user is not a super admin',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'No library has one of the public IDs or slugs; no account was created',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/guests', name: 'create_guest', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:guest:create')]
    public function createGuest(#[MapRequestPayload] AdminCreateGuestRequest $request): JsonResponse
    {
        $link = $this->dispatch(CreateGuestAccountCommand::fromInput(trim($request->name), $request->expiry, array_values($request->libraries)));

        return $this->successResponse(GuestSetupLinkResource::from($link), Response::HTTP_CREATED);
    }

    #[OA\Operation\Post(
        path: '/api/admin/users/{publicId}/setup-link',
        summary: 'Issue a new setup link for a guest account',
        description: 'The earlier link stops working. The guest\'s passkeys, password and TOTP are removed and every session of the guest ends, so the friend sets the account up again through the new link.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Setup link issued',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: GuestSetupLinkResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'User not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The account is not a guest account (`details.reason` `not_a_guest_account`)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/setup-link', name: 'setup_link', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:guest:link')]
    public function issueSetupLink(string $publicId): JsonResponse
    {
        $link = $this->dispatch(new IssueGuestSetupLinkCommand($this->publicIdentifier($publicId)));

        return $this->successResponse(GuestSetupLinkResource::from($link));
    }

    #[OA\Operation\Post(
        path: '/api/admin/users/{publicId}/extend',
        summary: 'Extend a guest account',
        description: 'Counts the new expiry from the later of now and the current one; `never` removes the expiry. A guest account its expiry disabled stays disabled until it is enabled.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                schema: new OA\Schema(ref: AdminExtendGuestRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Guest account extended',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: AdminUserResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'User not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The account is not a guest account (`details.reason` `not_a_guest_account`)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/extend', name: 'extend_guest', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:guest:extend')]
    public function extendGuest(string $publicId, #[MapRequestPayload] AdminExtendGuestRequest $request): JsonResponse
    {
        $user = $this->dispatch(ExtendGuestAccountCommand::fromInput($this->publicIdentifier($publicId), $request->expiry));

        return $this->successResponse(AdminUserResource::from($user));
    }

    #[OA\Operation\Post(
        path: '/api/admin/users/{publicId}/enable',
        summary: 'Enable a user',
        responses: [
            new OA\Response(
                response: '200',
                description: 'User enabled',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: AdminUserResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'User not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/enable', name: 'enable', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[CliCounterpart('app:user:enable')]
    public function enable(string $publicId): JsonResponse
    {
        $publicId = $this->publicIdentifier($publicId);
        $user = $this->dispatch(new EnableUserCommand($publicId));

        return $this->successResponse(AdminUserResource::from($user));
    }

    /**
     * Whether the request changes the signed-in administrator's own address. The edit dialog
     * sends the address with every save, so an unchanged one is a rename, not a change.
     */
    private function changesOwnEmail(string $publicId, string $email): bool
    {
        if (!$this->isSignedInUser($publicId)) {
            return false;
        }

        try {
            return Email::fromString($email)->toString() !== $this->userLookup->byIdentifier($publicId)->getEmail();
        } catch (\InvalidArgumentException) {
            return true;
        }
    }

    /**
     * Whether the target is the signed-in administrator, who changes their own address and
     * password through the self-service routes, with step-up, and turns their own TOTP off
     * with a current code. The console has no such limit.
     */
    private function isSignedInUser(string $publicId): bool
    {
        $signedIn = $this->security->getUser();

        return $signedIn instanceof AuthenticatedUserIdentityInterface
            && $this->userLookup->byIdentifier($publicId)->getId()->toString() === $signedIn->getId();
    }

    private function publicIdentifier(string $value): string
    {
        try {
            return PublicId::fromString($value)->toString();
        } catch (\InvalidArgumentException) {
            throw new UserNotFoundException('User not found.');
        }
    }

    /** Dispatches synchronously and returns the handler's result. */
    private function dispatch(object $message): mixed
    {
        return $this->commandBus->dispatch($message)->last(HandledStamp::class)?->getResult();
    }
}
