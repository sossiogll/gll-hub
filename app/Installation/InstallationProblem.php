<?php

declare(strict_types=1);

namespace App\Installation;

/** Why an installation did not happen. In every case the packages in use stay as they were. */
enum InstallationProblem: string
{
    /** Another one is running: worth asking again. */
    case Busy = 'busy';
    case FolderNotWritable = 'folder_not_writable';
    /** The repositories do not answer: worth asking again. */
    case Unreachable = 'unreachable';
    /** No version of the packages fits this core and the other packages. */
    case DoesNotFit = 'does_not_fit';
    /** Composer failed for another reason. */
    case ComposerFailed = 'composer_failed';
    /** It is a Composer package, but not one of gllHub. */
    case NotAPackage = 'not_a_package';
    /** Installed, but its code does not load or breaks the contract. */
    case Refused = 'refused';
    case NotInstalled = 'not_installed';
    /** Another package needs it. */
    case Needed = 'needed';
    /** The process ended before the installation did. */
    case Interrupted = 'interrupted';
    /** A defect of the core: the log has the details. */
    case Unexpected = 'unexpected';
}
