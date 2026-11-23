<?php

declare(strict_types=1);

namespace App\Placeholder;

use App\Api\Op;
use App\Api\ProblemException;

/**
 * Hosting stack (ADR-0014, ADR-0015): DNS, certificates, mail, runtimes, files, terminal, SSH/SFTP, extension library, ingress.
 * Every operation is routed (so `tests/Contract` can prove contract and code agree) and answers 501 `feature.not_available`.
 * The capability of each operation is enforced first by `CapabilityListener`; `x-content` and `x-reauth` apply once the operations are implemented.
 */
final class HostingNotAvailableController
{
    #[Op('GET', '/certificates', 'listCertificates', 'certificate.read')]
    #[Op('POST', '/certificates', 'createCertificate', 'certificate.manage')]
    #[Op('POST', '/certificates/custom', 'uploadCustomCertificate', 'certificate.manage')]
    #[Op('GET', '/certificates/{certificateId}', 'getCertificate', 'certificate.read')]
    #[Op('PATCH', '/certificates/{certificateId}', 'updateCertificate', 'certificate.manage')]
    #[Op('DELETE', '/certificates/{certificateId}', 'deleteCertificate', 'certificate.manage')]
    #[Op('POST', '/certificates/{certificateId}/renew', 'renewCertificate', 'certificate.manage')]
    #[Op('GET', '/mail/servers', 'listMailServers', 'mailserver.read')]
    #[Op('POST', '/mail/servers', 'createMailServer', 'mailserver.manage')]
    #[Op('GET', '/mail/servers/{mailServerId}', 'getMailServer', 'mailserver.read')]
    #[Op('PATCH', '/mail/servers/{mailServerId}', 'updateMailServer', 'mailserver.manage')]
    #[Op('DELETE', '/mail/servers/{mailServerId}', 'deleteMailServer', 'mailserver.manage')]
    #[Op('POST', '/mail/servers/{mailServerId}/check', 'checkMailServer', 'mailserver.manage')]
    #[Op('PUT', '/mail/servers/{mailServerId}/replication', 'setMailReplication', 'mailserver.manage')]
    #[Op('GET', '/mail/servers/{mailServerId}/queue', 'getMailQueue', 'mailserver.read')]
    #[Op('GET', '/mail/domains', 'listMailDomains', 'mail.read')]
    #[Op('POST', '/mail/domains', 'createMailDomain', 'mail.manage')]
    #[Op('GET', '/mail/domains/{mailDomainId}', 'getMailDomain', 'mail.read')]
    #[Op('PATCH', '/mail/domains/{mailDomainId}', 'updateMailDomain', 'mail.manage')]
    #[Op('DELETE', '/mail/domains/{mailDomainId}', 'deleteMailDomain', 'mail.manage')]
    #[Op('POST', '/mail/domains/{mailDomainId}/dkim/rotate', 'rotateMailDkim', 'mail.manage')]
    #[Op('GET', '/mail/domains/{mailDomainId}/client-setup', 'getMailClientSetup', 'mail.read')]
    #[Op('GET', '/mail/domains/{mailDomainId}/spam', 'getMailSpamSettings', 'mail.read')]
    #[Op('PUT', '/mail/domains/{mailDomainId}/spam', 'setMailSpamSettings', 'mail.manage')]
    #[Op('GET', '/mail/domains/{mailDomainId}/mailboxes', 'listMailboxes', 'mail.read')]
    #[Op('POST', '/mail/domains/{mailDomainId}/mailboxes', 'createMailbox', 'mail.manage')]
    #[Op('GET', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}', 'getMailbox', 'mail.read')]
    #[Op('PATCH', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}', 'updateMailbox', 'mail.manage')]
    #[Op('DELETE', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}', 'deleteMailbox', 'mail.manage')]
    #[Op('POST', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/password', 'setMailboxPassword', 'mail.manage')]
    #[Op('GET', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords', 'listMailAppPasswords', 'mail.read')]
    #[Op('POST', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords', 'createMailAppPassword', 'mail.manage')]
    #[Op('DELETE', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords/{appPasswordId}', 'revokeMailAppPassword', 'mail.manage')]
    #[Op('GET', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/autoresponder', 'getMailAutoresponder', 'mail.read')]
    #[Op('PUT', '/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/autoresponder', 'setMailAutoresponder', 'mail.manage')]
    #[Op('GET', '/mail/domains/{mailDomainId}/aliases', 'listMailAliases', 'mail.read')]
    #[Op('POST', '/mail/domains/{mailDomainId}/aliases', 'createMailAlias', 'mail.manage')]
    #[Op('PATCH', '/mail/domains/{mailDomainId}/aliases/{aliasId}', 'updateMailAlias', 'mail.manage')]
    #[Op('DELETE', '/mail/domains/{mailDomainId}/aliases/{aliasId}', 'deleteMailAlias', 'mail.manage')]
    #[Op('GET', '/mail/deliverability', 'listMailDeliverability', 'mail.read')]
    #[Op('POST', '/mail/domains/{mailDomainId}/deliverability/check', 'checkMailDeliverability', 'mail.manage')]
    #[Op('GET', '/environments/{environmentId}/ssh', 'getEnvironmentSsh', 'ssh.read')]
    #[Op('GET', '/environments/{environmentId}/ssh-users', 'listSshUsers', 'ssh.read')]
    #[Op('POST', '/environments/{environmentId}/ssh-users', 'createSshUser', 'ssh.manage')]
    #[Op('GET', '/environments/{environmentId}/ssh-users/{sshUserId}', 'getSshUser', 'ssh.read')]
    #[Op('PATCH', '/environments/{environmentId}/ssh-users/{sshUserId}', 'updateSshUser', 'ssh.manage')]
    #[Op('DELETE', '/environments/{environmentId}/ssh-users/{sshUserId}', 'deleteSshUser', 'ssh.manage')]
    #[Op('GET', '/environments/{environmentId}/files', 'listEnvironmentFiles', 'files.read')]
    #[Op('GET', '/environments/{environmentId}/files/content', 'getEnvironmentFileContent', 'files.read')]
    #[Op('PUT', '/environments/{environmentId}/files/content', 'putEnvironmentFileContent', 'files.write')]
    #[Op('POST', '/environments/{environmentId}/files/upload', 'uploadEnvironmentFiles', 'files.write')]
    #[Op('POST', '/environments/{environmentId}/files/download', 'createEnvironmentFileDownload', 'files.read')]
    #[Op('POST', '/environments/{environmentId}/files/ops', 'runEnvironmentFileOp', 'files.write')]
    #[Op('POST', '/environments/{environmentId}/terminal-sessions', 'createTerminalSession', 'terminal.use')]
    #[Op('DELETE', '/environments/{environmentId}/terminal-sessions/{terminalSessionId}', 'closeTerminalSession', 'terminal.use')]
    #[Op('GET', '/store/packages/lookup', 'lookupPackage', 'package.read')]
    #[Op('GET', '/projects/{projectId}/packages', 'listProjectPackages', 'package.read')]
    #[Op('POST', '/projects/{projectId}/packages', 'installProjectPackage', 'package.manage')]
    #[Op('GET', '/projects/{projectId}/packages/{packageId}', 'getProjectPackage', 'package.read')]
    #[Op('PATCH', '/projects/{projectId}/packages/{packageId}', 'updateProjectPackage', 'package.manage')]
    #[Op('DELETE', '/projects/{projectId}/packages/{packageId}', 'deleteProjectPackage', 'package.manage')]
    #[Op('GET', '/system/store/sources', 'listStoreSources', 'storesource.read')]
    #[Op('POST', '/system/store/sources', 'createStoreSource', 'storesource.manage')]
    #[Op('GET', '/system/store/sources/{storeSourceId}', 'getStoreSource', 'storesource.read')]
    #[Op('PATCH', '/system/store/sources/{storeSourceId}', 'updateStoreSource', 'storesource.manage')]
    #[Op('DELETE', '/system/store/sources/{storeSourceId}', 'deleteStoreSource', 'storesource.manage')]
    #[Op('POST', '/system/store/sources/{storeSourceId}/sync', 'syncStoreSource', 'storesource.manage')]
    #[Op('GET', '/system/ingress', 'getIngress', 'ingress.read')]
    #[Op('PUT', '/system/ingress', 'updateIngress', 'ingress.manage')]
    #[Op('POST', '/system/ingress/test', 'testIngress', 'ingress.manage')]
    public function __invoke(): never
    {
        throw new ProblemException(501, 'feature.not_available');
    }
}
