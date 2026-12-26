import type { TFunction } from 'i18next'
import type { AdministratorActionResource } from '@/shared/api-client/gen/endpoints'

function names(value: unknown): string[] {
  return Array.isArray(value) ? value.map(String) : []
}

function actorName(t: TFunction, action: AdministratorActionResource): string {
  if (action.byConsole) {
    return t('admin.actions.console')
  }

  return action.actor?.name ?? t('admin.actions.deletedAdministrator')
}

/** A stored setting value; null is the user without a choice of their own. */
function settingValue(t: TFunction, value: unknown): string {
  if (value === null || value === undefined) {
    return t('admin.actions.defaultValue')
  }
  if (typeof value === 'boolean') {
    return t(value ? 'admin.actions.on' : 'admin.actions.off')
  }

  return typeof value === 'string' ? value : JSON.stringify(value)
}

function describeClearedLimiters(t: TFunction, action: AdministratorActionResource): string {
  const cleared = names(action.details.limiters)
  const failed = names(action.details.failed)
  const sentence = t('admin.actions.limitersCleared', {
    count: cleared.length,
    actor: actorName(t, action),
    name: cleared[0],
  })

  return failed.length === 0
    ? sentence
    : `${sentence} ${t('admin.actions.limitersFailed', { names: failed.join(', ') })}`
}

/** One sentence that says who did what to whom. */
export function describeAdministratorAction(t: TFunction, action: AdministratorActionResource): string {
  const { details } = action
  const actor = actorName(t, action)
  const user = action.affectedUser?.name ?? t('admin.actions.deletedUser')

  switch (action.action) {
    case 'party_ended':
      return action.affectedUser === null
        ? t('admin.actions.partyEnded', { actor })
        : t('admin.actions.partyOfHostEnded', { actor, user })
    case 'party_member_removed':
      return t(details.member === true ? 'admin.actions.memberRemoved' : 'admin.actions.nonMemberRemoved', { actor, user })
    case 'party_room_deleted':
      return t('admin.actions.roomDeleted', { actor, user })
    case 'rate_limiters_cleared':
      return describeClearedLimiters(t, action)
    case 'user_setting_changed':
      return t('admin.actions.settingChanged', {
        actor,
        user,
        key: details.key,
        from: settingValue(t, details.oldValue),
        to: settingValue(t, details.newValue),
      })
    case 'person_changed':
      return t('admin.actions.personChanged', { actor, operation: details.operation })
  }
}
