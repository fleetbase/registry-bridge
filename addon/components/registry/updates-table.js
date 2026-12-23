import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { formatDistanceToNow, isValid } from 'date-fns';
import { PERMISSIONS } from '../../utils/extension-state';
import { matchesQuery } from '../../services/library';

/** A release's date as "3 days ago", or null. */
export function releasedAgo(value) {
    const date = value ? new Date(value) : null;
    return date && isValid(date) ? formatDistanceToNow(date, { addSuffix: true }) : null;
}

/** The latest release's notes as lines, without list marks. */
export function noteLines(notes) {
    return String(notes ?? '')
        .split(/\r?\n/)
        .map((line) => line.replace(/^\s*(?:[-*+•]|\d+[.)])\s*/, '').trim())
        .filter(Boolean);
}

/**
 * `Registry::UpdatesTable` — the Library's Updates (E7b): every installed extension, those with an update first and
 * ticked, with the installed and latest versions, when the release came out, its first line of notes and the
 * auto-update policy. Update selected runs them one after another (install-jobs); a row opens its release notes in a
 * sheet with Update to <version>.
 *
 * @argument {Array} installed the installed extensions
 * @argument {String} [query] the Library's search
 */
export default class RegistryUpdatesTableComponent extends Component {
    @service installJobs;
    @service extensionPanel;
    @service abilities;
    @service intl;

    /** Ids the user unticked; every update is ticked until then. */
    @tracked unticked = [];
    /** The extension whose release notes are open. */
    @tracked notesFor = null;
    @tracked notesRecord = null;

    get canUpdate() {
        return this.abilities.can(PERMISSIONS.install);
    }

    get rows() {
        const installed = (this.args.installed ?? []).filter((extension) => matchesQuery(extension, this.args.query));
        const ready = installed.filter((extension) => extension.update_available === true);
        const current = installed.filter((extension) => extension.update_available !== true);
        return [...ready, ...current].map((extension) => {
            const hasUpdate = extension.update_available === true;
            const running = this.installJobs.progressFor(extension);
            return {
                extension,
                id: extension.id,
                hasUpdate,
                running: Boolean(running),
                selected: hasUpdate && !running && !this.unticked.includes(extension.id),
                released: releasedAgo(this.releaseDate(extension)),
                note: noteLines(extension.meta?.latest_release?.notes)[0] ?? null,
            };
        });
    }

    releaseDate(extension) {
        const release = extension?.meta?.latest_release;
        if (release?.published_at) {
            return release.published_at;
        }
        const versions = extension?.versions ?? extension?.meta?.versions;
        return Array.isArray(versions) ? (versions.find((entry) => entry?.version === extension.latest_version)?.published_at ?? null) : null;
    }

    get selected() {
        return this.rows.filter((row) => row.selected);
    }

    get selectable() {
        return this.rows.filter((row) => row.hasUpdate && !row.running);
    }

    get allSelected() {
        return this.selectable.length > 0 && this.selected.length === this.selectable.length;
    }

    @action toggle(row) {
        this.unticked = row.selected ? [...this.unticked, row.id] : this.unticked.filter((id) => id !== row.id);
    }

    @action toggleAll() {
        this.unticked = this.allSelected ? this.selectable.map((row) => row.id) : [];
    }

    /** Update selected: one after another, so each finishes (or rolls back) before the next starts. */
    @action updateSelected() {
        const extensions = this.selected.map((row) => row.extension);
        this.unticked = [];
        return this.installJobs.startQueue('update', extensions);
    }

    // ── Release notes ─────────────────────────────────────────────────

    get notes() {
        const extension = this.notesRecord ?? this.notesFor;
        if (!extension) {
            return null;
        }
        const versions = extension.versions ?? extension.meta?.versions;
        return {
            extension,
            title: `${extension.name} ${extension.latest_version ?? ''}`.trim(),
            released: releasedAgo(this.releaseDate(extension)),
            lines: noteLines(extension.meta?.latest_release?.notes),
            earlier: (Array.isArray(versions) ? versions : []).filter((entry) => entry?.version && entry.version !== extension.latest_version).slice(0, 6),
            hasUpdate: extension.update_available === true,
            running: Boolean(this.installJobs.progressFor(extension)),
        };
    }

    @action openNotes(row) {
        this.notesFor = row.extension;
        this.notesRecord = null;
        const id = row.extension.public_id ?? row.extension.id;
        // The list has the latest notes; the listing adds the earlier releases.
        this.extensionPanel
            .load(id)
            .then((record) => {
                if (this.notesFor === row.extension) {
                    this.notesRecord = record;
                }
            })
            .catch(() => {});
    }

    @action closeNotes() {
        this.notesFor = null;
        this.notesRecord = null;
    }

    @action updateFromNotes() {
        const extension = this.notesFor;
        this.closeNotes();
        return this.installJobs.start('update', extension);
    }
}
