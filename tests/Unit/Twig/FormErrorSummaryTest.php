<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Form\Extension\CollectionEntryNameTypeExtension;
use App\Form\Model\TimeRuleSettings;
use App\Form\Model\TimeRulesSettings;
use App\Form\Model\TimeSlotSettings;
use App\Form\TimeRulesType;
use App\Twig\FormErrorSummary;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;

class FormErrorSummaryTest extends TestCase
{
    private const string NARROW_NO_BREAK_SPACE = "\u{202F}";

    public function testAFormWithoutErrorHasNoEntry(): void
    {
        $form = $this->buildFormWithTextAndChoiceAndCompoundChildren();

        $entries = (new FormErrorSummary())->listEntries($form->createView());

        $this->assertSame([], $entries);
    }

    public function testEveryErrorIsListedInPageOrderWithTheIdOfTheElementToReach(): void
    {
        $form = $this->buildFormWithTextAndChoiceAndCompoundChildren();
        $form->addError(new FormError('La configuration a changé.'));
        $form->get('name')->addError(new FormError('Saisissez un nom.'));
        $form->get('mode')->addError(new FormError('Choisissez un mode.'));
        $form->get('rule')->addError(new FormError('Cette règle est incomplète.'));
        $form->get('rule')->get('startTime')->addError(new FormError('Heure invalide.'));

        $entries = (new FormErrorSummary())->listEntries($form->createView());

        $this->assertSame(
            [
                ['target_form_error1', 'La configuration a changé.'],
                ['target_form_name', 'Nom' . self::NARROW_NO_BREAK_SPACE . ': Saisissez un nom.'],
                ['target_form_mode', 'Mode' . self::NARROW_NO_BREAK_SPACE . ': Choisissez un mode.'],
                ['target_form_rule_error1', 'Cette règle est incomplète.'],
                ['target_form_rule_startTime', 'Début' . self::NARROW_NO_BREAK_SPACE . ': Heure invalide.'],
            ],
            $this->describeEntries($form),
        );
    }

    public function testAFieldWithSeveralErrorsKeepsOneEntryPerError(): void
    {
        $form = $this->buildFormWithTextAndChoiceAndCompoundChildren();
        $form->get('rule')->addError(new FormError('Première erreur.'));
        $form->get('rule')->addError(new FormError('Deuxième erreur.'));

        $this->assertSame(
            [
                ['target_form_rule_error1', 'Première erreur.'],
                ['target_form_rule_error2', 'Deuxième erreur.'],
            ],
            $this->describeEntries($form),
        );
    }

    public function testAFieldWithoutLabelListsTheMessageAlone(): void
    {
        $form = $this->buildFormWithTextAndChoiceAndCompoundChildren();
        $form->get('rule')->get('endTime')->addError(new FormError('Heure invalide.'));
        $form->get('rule')->get('hiddenLabel')->addError(new FormError('Valeur invalide.'));

        $this->assertSame(
            [
                ['target_form_rule_endTime', 'Heure invalide.'],
                ['target_form_rule_hiddenLabel', 'Valeur invalide.'],
            ],
            $this->describeEntries($form),
        );
    }

    public function testALabelWrittenAsASentenceLosesItsFinalPeriodBeforeTheMessage(): void
    {
        $form = Forms::createFormFactory()->createNamedBuilder('target_form', FormType::class)
            ->add('confirmReplacement', TextType::class, ['label' => 'Je confirme le remplacement.'])
            ->getForm();
        $form->get('confirmReplacement')->addError(new FormError('Cochez la confirmation.'));

        $this->assertSame(
            [['target_form_confirmReplacement', 'Je confirme le remplacement' . self::NARROW_NO_BREAK_SPACE . ': Cochez la confirmation.']],
            $this->describeEntries($form),
        );
    }

    public function testAnErrorInsideANamedCollectionRowStartsWithTheRowNameAndPosition(): void
    {
        $firstRule = new TimeRuleSettings();
        $firstRule->timeSlots = [new TimeSlotSettings()];
        $secondRule = new TimeRuleSettings();
        $secondRule->timeSlots = [new TimeSlotSettings(), new TimeSlotSettings()];
        $timeRulesSettings = new TimeRulesSettings();
        $timeRulesSettings->timeRules = [$firstRule, $secondRule];

        $form = Forms::createFormFactoryBuilder()
            ->addTypeExtension(new CollectionEntryNameTypeExtension())
            ->getFormFactory()
            ->createNamed('time_rules', TimeRulesType::class, $timeRulesSettings);
        $timeRules = $form->get('timeRules');
        $timeRules->get('0')->addError(new FormError('Choisissez au moins un jour pour cette règle.'));
        $timeRules->get('1')->addError(new FormError('Choisissez au moins un jour pour cette règle.'));
        $timeRules->get('1')->get('timeSlots')->addError(new FormError('Chaque créneau a besoin d\'un début et d\'une fin.'));
        $timeRules->get('1')->get('timeSlots')->get('1')->get('endTime')->addError(new FormError('Heure invalide.'));

        $this->assertSame(
            [
                ['time_rules_timeRules_0_error1', 'Règle de priorité 1 – Choisissez au moins un jour pour cette règle.'],
                ['time_rules_timeRules_1_error1', 'Règle de priorité 2 – Choisissez au moins un jour pour cette règle.'],
                ['time_rules_timeRules_1_timeSlots_error1', 'Règle de priorité 2 – Créneaux horaires' . self::NARROW_NO_BREAK_SPACE . ': Chaque créneau a besoin d\'un début et d\'une fin.'],
                ['time_rules_timeRules_1_timeSlots_1_endTime', 'Règle de priorité 2 – Créneau 2 – Fin' . self::NARROW_NO_BREAK_SPACE . ': Heure invalide.'],
            ],
            $this->describeEntries($form),
        );
    }

    public function testAnErrorInsideACollectionRowWithoutNameKeepsItsLabelAlone(): void
    {
        $form = Forms::createFormFactoryBuilder()
            ->addTypeExtension(new CollectionEntryNameTypeExtension())
            ->getFormFactory()
            ->createNamedBuilder('target_form', FormType::class, ['keys' => ['first', 'second']])
            ->add('keys', CollectionType::class, ['entry_type' => TextType::class, 'entry_options' => ['label' => 'Clé']])
            ->getForm();
        $form->get('keys')->get('1')->addError(new FormError('Clé invalide.'));

        $this->assertSame(
            [['target_form_keys_1', 'Clé' . self::NARROW_NO_BREAK_SPACE . ': Clé invalide.']],
            $this->describeEntries($form),
        );
    }

    private function buildFormWithTextAndChoiceAndCompoundChildren(): FormInterface
    {
        $formFactory = Forms::createFormFactory();

        return $formFactory->createNamedBuilder('target_form', FormType::class)
            ->add('name', TextType::class, ['label' => 'Nom'])
            ->add('mode', ChoiceType::class, [
                'label' => 'Mode',
                'expanded' => true,
                'choices' => ['Ouvert' => 'open', 'Fermé' => 'closed'],
            ])
            ->add(
                $formFactory->createNamedBuilder('rule', FormType::class, null, ['label' => false, 'error_bubbling' => false])
                    ->add('startTime', TextType::class, ['label' => 'Début'])
                    ->add('endTime', TextType::class)
                    ->add('hiddenLabel', TextType::class, ['label' => false]),
            )
            ->getForm();
    }

    /**
     * @return list<array{string, string}>
     */
    private function describeEntries(FormInterface $form): array
    {
        $entries = (new FormErrorSummary())->listEntries($form->createView());

        return array_map(
            static fn ($entry): array => [$entry->targetId, $entry->text],
            $entries,
        );
    }
}
