import type { components } from './schema'

export type S = components['schemas']
export type Me = S['Me']
export type Job = S['Job']
export type Plan = S['Plan']
export type Problem = S['Problem']
export type Locale = S['Locale']
export type Customer = S['Customer']
export type Subscription = S['Subscription']
export type Service = S['Service']
export type Domain = S['Domain']
export type Backup = S['Backup']
export type NexusNode = S['Node']
export type Notification = S['Notification']
export type LogLine = S['LogLine']
export type Limits = S['Limits']
export type AiModelRef = S['AiModelRef']
export type AiLocation = S['AiLocation']
export type AutomationStep = S['AutomationStep']
export type AutomationDefinition = S['AutomationDefinition']

/** Paginated envelope used by every collection endpoint. */
export interface Page<T> { items: T[]; total: number; page: number; perPage: number }
export type Channel = S['Channel']
