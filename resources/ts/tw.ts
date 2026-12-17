// Marks a string of Tailwind classes, so Prettier's Tailwind plugin sorts it (.prettierrc.json names `tw`). The
// plugin sorts class attributes in markup, but not a string the script assigns to className (#225).
export function tw(strings: TemplateStringsArray): string {
    return strings.join('');
}
