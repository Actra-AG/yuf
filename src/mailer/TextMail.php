<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   LGPL-2.1-only
 */

declare(strict_types=1);

/**
 * Integral adaptive work to derived PHPMailer classes by Actra AG.
 * For the original library, please see:
 *
 * @see       https://github.com/PHPMailer/PHPMailer/ The PHPMailer GitHub project
 * @author    Marcus Bointon (Synchro/coolbru) <phpmailer@synchromedia.co.uk>
 * @author    Jim Jagielski (jimjag) <jimjag@gmail.com>
 * @author    Andy Prevost (codeworxtech) <codeworxtech@users.sourceforge.net>
 * @author    Brent R. Matzelle (original founder)
 * @author    Actra AG (for this class)  - www.actra.ch
 * @copyright 2012 - 2020 Marcus Bointon
 * @copyright 2010 - 2012 Jim Jagielski
 * @copyright 2004 - 2009 Andy Prevost
 * @copyright 2022 Actra AG
 * @license   https://www.gnu.org/licenses/old-licenses/lgpl-2.1.html GNU Lesser General Public License, version 2.1
 *            only (LGPL-2.1-only, as PHPMailer), see the file LICENSE in src/mailer/. Changed by Actra AG: reduced,
 *            split into classes and adapted to the yuf coding standard; see the Git history of yuf for details.
 * @note      This program is distributed in the hope that it will be useful - WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE.
 */

namespace actra\yuf\mailer;

final class TextMail extends AbstractMail
{
    public function __construct(
        string $senderEmail,
        string $fromEmail,
        string $fromName,
        string $toEmail,
        string $toName,
        string $subject,
        string $textBody,
        MailerCharsetEnum $charSet = MailerCharsetEnum::UTF8,
        MailerEncodingEnum $encoding = MailerEncodingEnum::QUOTED_PRINTABLE,
        MailerPriorityEnum $priority = MailerPriorityEnum::NORMAL,
        bool $endWithBlankLine = false,
    ) {
        parent::__construct(
            senderEmail: $senderEmail,
            fromEmail: $fromEmail,
            fromName: $fromName,
            toEmail: $toEmail,
            toName: $toName,
            subject: $subject,
            charSet: $charSet,
            encoding: $encoding,
            priority: $priority,
        );
        $this->setTextBody(textBody: $textBody, endWithBlankLine: $endWithBlankLine);
    }
}
