export function canAccessServiceConsole(user: { id?: unknown } | null | undefined): boolean {
  return user?.id === 1 || user?.id === '1'
}
