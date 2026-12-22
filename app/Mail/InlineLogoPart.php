<?php

namespace App\Mail;

use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\ParameterizedHeader;
use Symfony\Component\Mime\Part\DataPart;

/**
 * A picture that is only shown inside an email, never listed as something attached to it.
 *
 * Mail apps such as Gmail show every picture that has a file name as an attachment too, under the message. Symfony gives each embedded
 * picture a name (the file's own, or else its content id), so this part removes the name and file name from what is sent. What is left
 * is "inline" plus a content id, which is all the page needs to find it (<img src="cid:...">).
 */
class InlineLogoPart extends DataPart
{
    public function getPreparedHeaders(): Headers
    {
        $headers = parent::getPreparedHeaders();

        foreach (['Content-Type', 'Content-Disposition'] as $name) {
            $header = $headers->get($name);
            if ($header instanceof ParameterizedHeader) {
                $header->setParameter('name', null);
                $header->setParameter('filename', null);
            }
        }

        return $headers;
    }
}
