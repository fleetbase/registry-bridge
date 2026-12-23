import RegistryExtensionDetailComponent from './extension-detail';

/**
 * `Registry::ExtensionHeader` — the top of an extension's sheet or page (E3a): its icon, name and badge, who
 * publishes it, its category and the apps it adds to, then the install button and the ⋯ menu (open it where it
 * lives, its docs, Remove… with what stops and what stays). While it is being removed the buttons give way to
 * "Removing…". It shares the extension's facts with `Registry::ExtensionDetail`.
 *
 * @argument {Object} extension
 * @argument {String} [titleId] the id of the name, which labels the sheet
 */
export default class RegistryExtensionHeaderComponent extends RegistryExtensionDetailComponent {}
