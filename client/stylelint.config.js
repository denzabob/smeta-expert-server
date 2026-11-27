/**
 * Правила стилей дизайн-системы (UI_UX_ROADMAP.md, блок 2.7; UI_UX_CONCEPT.md §4).
 *
 * Проверяются только «чистые» области, перечисленные в скрипте `lint:style`
 * (общие компоненты и новые экраны). Старые экраны добавляются туда по мере
 * перевода на токены — так правила не тонут в тысячах унаследованных нарушений.
 */
export default {
  overrides: [
    { files: ['**/*.vue', '**/*.html'], customSyntax: 'postcss-html' },
    { files: ['**/*.scss'], customSyntax: 'postcss-scss' },
  ],
  rules: {
    // Цвета — только через токены: var(--color-*), rgb(var(--v-theme-*)), var(--ds-*)
    'color-no-hex': [true, { message: 'Цвет задаётся токеном (var(--color-*) или rgb(var(--v-theme-*))), а не hex' }],
    'color-named': ['never', { message: 'Цвет задаётся токеном, а не именем цвета' }],
    // Размер шрифта — только ступени типографики (var(--text-*) через font, или var(--…))
    'declaration-property-value-allowed-list': [
      {
        'font-size': ['/^var\\(--/', 'inherit'],
      },
      { message: 'Размер шрифта — токеном (font: var(--text-*) или font-size: var(--…))' },
    ],
    // !important — только с объяснением, почему иначе нельзя (обычно перебить глобальный legacy-стиль)
    'declaration-no-important': [true, { message: '!important — только с комментарием stylelint-disable-next-line и причиной' }],
  },
}
