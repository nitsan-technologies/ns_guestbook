<?php

namespace Nitsan\NsGuestbook\Controller;

use TYPO3\CMS\Core\Mail\MailMessage;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Fluid\View\StandaloneView;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Pagination\SimplePagination;
use Nitsan\NsGuestbook\Domain\Model\Nsguestbook;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Extbase\Pagination\QueryResultPaginator;
use Nitsan\NsGuestbook\Domain\Repository\NsguestbookRepository;
use TYPO3\CMS\Extbase\Configuration\ConfigurationManagerInterface;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Utility\VersionNumberUtility;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Log\LogManager;
use Symfony\Component\Mime\Address;
use TYPO3\CMS\Extbase\Http\ForwardResponse;

/***************************************************************
 *
 *  Copyright notice
 *
 *  (c) 2023
 *
 *  All rights reserved
 *
 *  This script is part of the TYPO3 project. The TYPO3 project is
 *  free software; you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation; either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  The GNU General Public License can be found at
 *  http://www.gnu.org/copyleft/gpl.html.
 *
 *  This script is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  This copyright notice MUST APPEAR in all copies of the script!
 ***************************************************************/

/**
 * NsguestbookController
 */
class NsguestbookController extends ActionController
{
    /**
     * nsguestbookRepository
     *
     * @var NsguestbookRepository
     */
    protected NsguestbookRepository $nsguestbookRepository;

    public function __construct(NsguestbookRepository $nsguestbookRepository)
    {
        $this->nsguestbookRepository = $nsguestbookRepository;
    }

    /**
     * action list
     *
     * @return ResponseInterface
     */
    public function listAction(): ResponseInterface
    {
        $nsguestbooks = $this->nsguestbookRepository->findSorted($this->settings);
        $currentPage = $this->request->hasArgument('currentPage')
            ? (int)$this->request->getArgument('currentPage')
            : 1;

        $itemsPerPage = (int)$this->settings['totalnumber'];
        $itemsPerPage = ($itemsPerPage < 1) ? 5 : $itemsPerPage;
        $paginator = new QueryResultPaginator($nsguestbooks, $currentPage, $itemsPerPage);
        $pagination = new SimplePagination($paginator);
        $this->view->assignMultiple([
            'pagination' => [
                'pagination' => $pagination,
                'paginator' => $paginator,
            ],
            'nsguestbooks' => $nsguestbooks,
            'settings' => $this->settings,
        ]);

        return $this->htmlResponse();
    }

    /**
     * action new
     *
     * @return ResponseInterface
     */
    public function newAction(): ResponseInterface
    {
        $request = $this->request->getQueryParams()['tx_nsguestbook_form'] ?? null;
        $submittedValues = $request['newNsguestbook'] ?? [];
        // Values forwarded from createAction after a validation error
        if ($this->request->hasArgument('nsguestbookdata')) {
            $forwardedValues = $this->request->getArgument('nsguestbookdata');
            if (is_array($forwardedValues)) {
                $submittedValues = $forwardedValues;
            }
        }
        if (!is_array($submittedValues)) {
            $submittedValues = [];
        }
        $request = ['newNsguestbook' => $submittedValues];
        if($this->settings['captcha'] == '0') {
            $versionNumber =  VersionNumberUtility::convertVersionStringToArray(VersionNumberUtility::getCurrentTypo3Version());
            if ($versionNumber['version_main'] <= '13') {
                // @extensionScannerIgnoreLine
                $GLOBALS['TSFE']->additionalFooterData[$this->request->getControllerExtensionKey()] = $GLOBALS['TSFE']->additionalFooterData[$this->request->getControllerExtensionKey()] ?? '';
                // @extensionScannerIgnoreLine
                $GLOBALS['TSFE']->additionalFooterData[$this->request->getControllerExtensionKey()] .= "
                <script src='https://www.google.com/recaptcha/api.js' type='text/javascript'></script>";
            } else {
                $pageRenderer = GeneralUtility::makeInstance(PageRenderer::class);
                $pageRenderer->addFooterData("<script src='https://www.google.com/recaptcha/api.js' type='text/javascript'></script>");
            }
        }
        $site = $this->request->getAttribute('site');
        $request['newNsguestbook']['sitekey'] = $site->getSettings()->get('ns_guestbook.sitekey') ?? '';
        $request['newNsguestbook']['secretkey'] = $site->getSettings()->get('ns_guestbook.secretkey') ?? '';
        $request['newNsguestbook']['termsRequired'] = $site->getSettings()->get('ns_guestbook.termsRequired') ?? '';
        $request['newNsguestbook']['termsTypolinkParameter'] = $site->getSettings()->get('ns_guestbook.termsTypolinkParameter') ?? '';
        

        $this->view->assign('nsguestbookdata', $request['newNsguestbook']);
        return $this->htmlResponse();
    }

    /**
     * action create
     *
     * @param Nsguestbook $newNsguestbook
     * @return ResponseInterface
     */
    public function createAction(Nsguestbook $newNsguestbook): ResponseInterface
    {
        $site = $this->request->getAttribute('site');
        $termsRequired = $site->getSettings()->get('ns_guestbook.termsRequired') ?? $this->settings['termsRequired'] ?? 0;
        $Autoaprrove = $site->getSettings()->get('ns_guestbook.autoApprove') ?? $this->settings['autoaprrove'] ?? 0;
        $settings = $this->settings;
        $error = 0;
        $mailerror = 0;
        if($termsRequired == '1' && !$newNsguestbook->getTerms()) {
            $error = 1;
        }
        if ($newNsguestbook->getName() == '' || $newNsguestbook->getEmail() == '') {
            $error = 1;
        }
      
        if ($newNsguestbook->getEmail() != '' &&  !(GeneralUtility::validEmail($newNsguestbook->getEmail()))) {
            $mailerror = 1;
        }

        $captcha = $this->request->getParsedBody()['g-recaptcha-response'] ?? '';
        if (!$captcha && $settings['captcha'] == 0) {
            $checkcaptchamsg = LocalizationUtility::translate(
                'controller.checkcaptcha.msg',
                'ns_guestbook'
            );
            $this->addFlashMessage($checkcaptchamsg, '', ContextualFeedbackSeverity::ERROR);
            return $this->forwardToNewForm($newNsguestbook);
        } else {
            $secretkey = $settings['secretkey'] ?? $site->getSettings()->get('ns_guestbook.secretkey');
            $response = json_decode(
                file_get_contents('https://www.google.com/recaptcha/api/siteverify?secret=' . $secretkey . '&response=' . $captcha . '&remoteip=' . $_SERVER['REMOTE_ADDR']),
                true
            );
            if (!$response['success'] && $settings['captcha'] == 0) {
                $wrongcaptcha = LocalizationUtility::translate(
                    'controller.wrongcaptcha.msg',
                    'ns_guestbook'
                );
                $this->addFlashMessage($wrongcaptcha, '', ContextualFeedbackSeverity::ERROR);
                return $this->forwardToNewForm($newNsguestbook);
            } else {
                if ($error == 1) {
                    $requireFields = LocalizationUtility::translate(
                        'controller.requireFields',
                        'ns_guestbook'
                    );

                    $mailfrmt = LocalizationUtility::translate(
                        'controller.mailfrmt',
                        'ns_guestbook'
                    );

                    $this->addFlashMessage($requireFields, '', ContextualFeedbackSeverity::ERROR);

                    if ($mailerror == 1) {
                        $this->addFlashMessage($mailfrmt, '', ContextualFeedbackSeverity::ERROR);
                    }

                    return $this->forwardToNewForm($newNsguestbook);
                }

                if ($mailerror == 1) {
                    $mailfrmt = LocalizationUtility::translate(
                        'controller.mailfrmt',
                        'ns_guestbook'
                    );
                    $this->addFlashMessage($mailfrmt, '', ContextualFeedbackSeverity::ERROR);
                    return $this->forwardToNewForm($newNsguestbook);
                }

                $thanksmsg = LocalizationUtility::translate(
                    'controller.thanks.msg',
                    'ns_guestbook'
                );

                $this->addFlashMessage($thanksmsg, '', ContextualFeedbackSeverity::OK);
                if ($Autoaprrove) {
                } else {
                    $newNsguestbook->setHidden('1');
                }
                $this->nsguestbookRepository->add($newNsguestbook);

                // Username and mail
                if (!empty($this->settings['adminEmail'])) {
                    $adminName = $this->settings['adminName'];
                    $adminEmail = $this->settings['adminEmail'];
            
                    $confirmationContent = [
                        'adminName' => $adminName,
                        'name' => $newNsguestbook->getName(),
                        'city' => $newNsguestbook->getCity(),
                        'email' => $newNsguestbook->getEmail(),
                        'website' => $newNsguestbook->getWebsite(),
                        'message' => $newNsguestbook->getMessage(),
                    ];
            
                    $emailSubject = $this->settings['emailSubject'];
            
                    $confirmationVariables = ['guest' => $confirmationContent];
            
                    if(filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                        $this->sendTemplateEmail(
                            [$adminEmail => $adminName],  // Recipient: Admin
                            [$newNsguestbook->getEmail() => $newNsguestbook->getName()], // Sender: Guestbook User
                            $emailSubject,
                            'MailTemplate',
                            $confirmationVariables
                        );
                    }
                }
            }
        }
        return $this->redirect('new');
    }

    /**
     * Re-display the form via an internal forward, keeping the submitted values
     * and the flash message without putting the values into the URL.
     */
    protected function forwardToNewForm(Nsguestbook $newNsguestbook): ResponseInterface
    {
        return (new ForwardResponse('new'))->withArguments([
            'nsguestbookdata' => [
                'name' => $newNsguestbook->getName(),
                'email' => $newNsguestbook->getEmail(),
                'website' => $newNsguestbook->getWebsite(),
                'city' => $newNsguestbook->getCity(),
                'message' => $newNsguestbook->getMessage(),
            ],
        ]);
    }

    /**
     * @param array $recipient recipient of the email in the format array('recipient@domain.tld' => 'Recipient Name')
     * @param array $sender sender of the email in the format array('sender@domain.tld' => 'Sender Name')
     * @param string $subject subject of the email
     * @param string $templateName template name (UpperCamelCase)
     * @param array $variables variables to be passed to the Fluid view
     */
    protected function sendTemplateEmail(
        array  $recipient,
        array  $sender,
        string $subject,
        string $templateName,
        array  $variables = []
    ): bool {
        $versionNumber =  VersionNumberUtility::convertVersionStringToArray(VersionNumberUtility::getCurrentTypo3Version());
        if ($versionNumber['version_main'] == '12') {
            /** @var StandaloneView $emailView */
            // @extensionScannerIgnoreLine
            $emailView = GeneralUtility::makeInstance(StandaloneView::class);
        
            // Setting up the request and localization
            $emailView->setRequest($this->request);
        
            $extbaseFrameworkConfiguration = $this->configurationManager->getConfiguration(ConfigurationManagerInterface::CONFIGURATION_TYPE_FRAMEWORK);
            $templateRootPath = GeneralUtility::getFileAbsFileName($extbaseFrameworkConfiguration['view']['templateRootPaths']['0']) ?? ['',''];
            $templatePathAndFilename = $templateRootPath . 'Email/' . $templateName . '.html';
        
            $emailView->setTemplatePathAndFilename($templatePathAndFilename);
            $emailView->assignMultiple($variables);
        
            $emailBody = $emailView->render();
        } else {
            $site = $this->request->getAttribute('site') ?? [];
            $viewFactory = GeneralUtility::makeInstance(ViewFactoryInterface::class);
        
            $frameworkConfiguration = $this->configurationManager->getConfiguration(
                ConfigurationManagerInterface::CONFIGURATION_TYPE_FRAMEWORK
            );

            if ($site->getSets()) {
                $templateRootPaths['0'] = $site->getSettings()->get('ns_guestbook.templateRootPath');
            } else {
                $templateRootPaths = $frameworkConfiguration['view']['templateRootPaths'];
            }

            $viewFactoryData = new ViewFactoryData(
                request: $this->request,
                templateRootPaths: $templateRootPaths,
            );

            $emailView = $viewFactory->create($viewFactoryData);
            $emailView->assignMultiple($variables);

            $emailBody = $emailView->render('Email/' . $templateName);
        }
        /** @var $message MailMessage */
        $message = GeneralUtility::makeInstance(MailMessage::class);
    
        try {
            $message->setTo($recipient)
                    ->setSubject($subject)
                    ->html($emailBody);

            // Build the From addresses directly so that special characters (<, >, ")
            // in the display name are not parsed as part of the email address.
            foreach ($sender as $email => $name) {
                if (is_numeric($email) || ctype_digit($email)) {
                    $message->addFrom(Address::create($name));
                } else {
                    $message->addFrom(new Address((string)$email, (string)$name));
                }
            }

            $mailer = GeneralUtility::makeInstance(MailerInterface::class);
            $mailer->send($message);
        } catch (\Throwable $e) {
            // A failing notification mail must not break the form submission
            // or prevent the already queued guestbook entry from being saved.
            GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__)->error(
                'Could not send guestbook notification email: ' . $e->getMessage(),
                ['exception' => $e]
            );
            return false;
        }
        return true;
    }
}
