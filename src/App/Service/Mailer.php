<?php

declare(strict_types=1);

namespace App\Service;

use App\DTO\EmailMessageDTO;
use App\Entity\Comment;
use App\Repository\EmailSubscriptionSettingsRepository;
use App\Repository\UserRepository;
use App\Utils\HashId;
use App\Utils\VerifyEmail;
use App\Worker\Reference as WorkerReference;
use DirectoryIterator;
use Exception;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;
use Twig\Environment as TwigEnvironment;
use Xelbot\Telegram\Robot;

class Mailer
{
    public function __construct(
        private MailerInterface $mailer,
        private TwigEnvironment $twig,
        private Robot $bot,
        private EmailSubscriptionSettingsRepository $subscriptionRepository,
        private UserRepository $userRepository,
        private LoggerInterface $logger,
        private QueueClient $queueClient,
        private string $frontendSite,
        private string $emailFrom,
    ) {
    }

    public function newComment(Comment $comment, string $emailTo, bool $spool = true): void
    {
        $emailTo = VerifyEmail::normalize($emailTo);
        $context = $this->context($comment);

        $template = $this->twig->load('mails/newComment.html.twig');
        $textTemplate = $this->twig->load('mails/newComment.txt.twig');

        $message = new EmailMessageDTO();

        $message->subject = 'Новый комментарий';
        $message->from = $this->emailFrom;
        $message->to = $emailTo;
        $message->messageHtml = $template->render($context);
        $message->messageText = $textTemplate->render($context);

        $spool ? $this->queueMessage($message) : $this->send($message);
    }

    public function replyComment(Comment $comment): void
    {
        $parent = $comment->getParent();
        if ($parent) {
            $emailTo = null;
            if ($user = $parent->getUser()) {
                $emailTo = $user->isValidEmail() ? $user->getEmail() : null;
            } elseif ($commentator = $parent->getCommentator()) {
                $emailTo = $commentator->isValidEmail() ? $commentator->getEmail() : null;
            }

            if ($emailTo) {
                $emailTo = VerifyEmail::normalize($emailTo);
                $unsubscribeLink = $this->unsubscribeLink($emailTo, EmailMessageDTO::TYPE_COMMENT_REPLY);

                $context = array_merge(
                    $this->context($comment),
                    [
                        'unsubscribeLink' => $unsubscribeLink,
                    ],
                );

                $template = $this->twig->load('mails/replyComment.html.twig');
                $textTemplate = $this->twig->load('mails/replyComment.txt.twig');

                $message = new EmailMessageDTO();

                $message->subject = 'Ответ на комментарий';
                $message->type = EmailMessageDTO::TYPE_COMMENT_REPLY;
                $message->from = $this->emailFrom;
                $message->to = $emailTo;
                $message->messageHtml = $template->render($context);
                $message->messageText = $textTemplate->render($context);
                $message->unsubscribeLink = $unsubscribeLink;

                $this->queueMessage($message);
            }
        }
    }

    /**
     * @param string[] $messages
     */
    public function systemNotification(array $messages, bool $spool = false): void
    {
        $admin = $this->userRepository->getAdmin();

        $emailTo = VerifyEmail::normalize($admin->getEmail());
        $unsubscribeLink = $this->unsubscribeLink($emailTo, EmailMessageDTO::TYPE_SYSTEM);

        $messages = $this->filteredSystemMessages($messages);
        if (!count($messages)) {
            return;
        }

        $context = [
            'messages' => $messages,
            'unsubscribeLink' => $unsubscribeLink,
        ];

        $template = $this->twig->load('mails/system.html.twig');
        $textTemplate = $this->twig->load('mails/system.txt.twig');

        $message = new EmailMessageDTO();

        $message->subject = 'Системное уведомление';
        $message->type = EmailMessageDTO::TYPE_SYSTEM;
        $message->from = $this->emailFrom;
        $message->to = $emailTo;
        $message->messageHtml = $template->render($context);
        $message->messageText = $textTemplate->render($context);
        $message->unsubscribeLink = $unsubscribeLink;

        $spool ? $this->queueMessage($message) : $this->send($message);
    }

    public function spoolSend(?int $messageLimit = null, ?int $timeLimit = null): int
    {
        $count = 0;
        $maxTime = $timeLimit + time();
        foreach (new DirectoryIterator($this->spoolPath()) as $fileInfo) {
            if ($this->spoolSendFile($fileInfo->getRealPath())) {
                $count++;
            } else {
                continue;
            }

            if ($messageLimit && $count >= $messageLimit) {
                break;
            }
            if ($timeLimit && time() > $maxTime) {
                break;
            }
        }

        return $count;
    }

    public function spoolSendFile(string $file): bool
    {
        if (!file_exists($file)) {
            return false;
        }

        if (substr($file, -8) !== '.message') {
            return false;
        }

        $result = false;
        if (rename($file, $file . '.sending')) {
            $message = unserialize(
                file_get_contents($file . '.sending'),
                ['allowed_classes' => [EmailMessageDTO::class]]
            );
            if ($this->send($message)) {
                $result = true;
                unlink($file . '.sending');
            }
        }

        return $result;
    }

    /**
     * @param string[] $messages
     *
     * @return string[]
     */
    public function filteredSystemMessages(array $messages): array
    {
        return array_values(array_filter(
            $messages,
            function (string $str) {
                return !(strpos($str, 'EmailSpoolSend') !== false && strpos($str, 'Error') === false);
            }
        ));
    }

    private function send(EmailMessageDTO $messageDTO): bool
    {
        if ($this->isBlocked($messageDTO)) {
            // successfully sent to black hole :)
            return true;
        }

        $successfullySent = true;
        try {
            $message = (new Email())
                ->subject($messageDTO->subject)
                ->from(new Address($messageDTO->from))
                ->to(new Address($messageDTO->to))
            ;

            if ($messageDTO->messageHtml) {
                $message->html($messageDTO->messageHtml);
            }
            if ($messageDTO->messageText) {
                $message->text($messageDTO->messageText);
            }

            if ($messageDTO->unsubscribeLink) {
                $headers = $message->getHeaders();
                $headers->addTextHeader(
                    'List-Unsubscribe',
                    sprintf('<%s%s>', $this->frontendSite, $messageDTO->unsubscribeLink)
                );
                $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }

            $this->mailer->send($message);
        } catch (Throwable $e) {
            $this->logger->error('email sent error', ['exception' => $e]);
            $this->bot->sendMessage(
                'email sent error: ' . $e->getMessage()
                . "\n\nfile: " . $e->getFile()
                . "\nline: " . $e->getLine()
            );

            $successfullySent = false;
        }

        return $successfullySent;
    }

    /**
     * Save message to spool
     */
    private function queueMessage(EmailMessageDTO $messageDTO): void
    {
        if ($this->isBlocked($messageDTO)) {
            return;
        }

        try {
            $randomBytes = bin2hex(random_bytes(3));
        } catch (Exception $e) {
            $randomBytes = dechex(mt_rand(0, 255) + 256 * mt_rand(0, 255) + 65536 * mt_rand(0, 255));
        }

        $fileName = sprintf(
            '%s/%X%s.message',
            $this->spoolPath(),
            (int)date('U'),
            strtoupper($randomBytes)
        );

        $fp = fopen($fileName, 'wb');
        fwrite($fp, serialize($messageDTO));
        fclose($fp);

        $this->queueClient->put(WorkerReference::TASK_SPOOL_SEND, ['file' => $fileName]);
    }

    private function spoolPath(): string
    {
        return APP_VAR_DIR . '/spool';
    }

    /**
     * @return array<string, string>
     */
    private function context(Comment $comment): array
    {
        $username = 'undefined';
        if ($user = $comment->getUser()) {
            $username = $user->getUsername();
        } elseif ($commentator = $comment->getCommentator()) {
            $username = $commentator->getName();
        }

        return [
            'topicTitle' => $comment->getPost()->getTitle(),
            'topicUrl' => '/article/' . $comment->getPost()->getUrl(),
            'username' => $username,
            'commentText' => $comment->getText(),
            'avatar' => $comment->getAvatarHash() . '.png',
        ];
    }

    private function isBlocked(EmailMessageDTO $messageDTO): bool
    {
        if ($messageDTO->type === EmailMessageDTO::TYPE_NONE) {
            return false;
        }

        $settings = $this->subscriptionRepository->findOneBy([
            'email' => $messageDTO->to,
            'type' => $messageDTO->type,
        ]);

        return $settings && $settings->isBlockSending();
    }

    private function unsubscribeLink(string $email, int $type): string
    {
        $settings = $this->subscriptionRepository->findOrCreate($email, $type);
        $hash = HashId::hash($settings->getId(), mt_rand(1, 9999));

        return '/email-unsubscribe/' . $hash;
    }
}
