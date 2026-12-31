<?php

namespace App\Support;

use App\User;

/**
 * The guide to Stores and property. One text per job, used in two places: the
 * "How this page works" box on the screen for that job, and the guide page.
 */
class PropertyGuide
{
    /**
     * rights: any one of them opens the topic. to: where "Take me there" goes.
     */
    public static function topics(): array
    {
        $all = ['equipment-view', 'equipment-desk', 'equipment-manage'];
        $manage = ['equipment-manage'];
        $desk = ['equipment-desk'];

        return [
            'find' => [
                'title' => __('Find an item'),
                'asks' => __('Where is laptop LAP-012? Who has it?'),
                'rights' => $all, 'to' => 'admin.equipment.items.index', 'icon' => 'fa-search',
                'steps' => [
                    __('Open the Property list and type a code, a name, a serial number or a room in the search box.'),
                    __('Use the lists beside it to see one room, one kind or one state only.'),
                    __('Press the code of an item to see everything about it: its room, who answers for it, who borrowed it, its moves and its repairs.'),
                ],
                'tip' => __('"Excel file" saves the list as you see it, with the filters that are on.'),
            ],
            // Only on the list itself: the guide has a topic for each of these.
            'list' => [
                'title' => __('Property list'), 'asks' => '', 'rights' => [], 'to' => 'admin.equipment.items.index', 'icon' => 'fa-list',
                'steps' => [
                    __('To find something, type its code, name, serial number or room, or choose from the lists, then press "Show".'),
                    __('Press a code to see everything about that item: who has it, its moves and its repairs.'),
                    __('To print stickers or move items, tick them. A bar with the buttons appears at the bottom.'),
                ],
                'tip' => __('To take a whole room, choose the room, press "Show", then tick the box at the top.'),
            ],
            'rooms' => [
                'title' => __('Add labs, classrooms and offices'),
                'asks' => __('We have a computer lab, a nursing lab and a store room.'),
                'rights' => $manage, 'to' => 'admin.equipment.places.index', 'icon' => 'fa-door-open',
                'steps' => [
                    __('Open Rooms and labs. If the timetable already has your classrooms, tick them and press "Add the ticked rooms".'),
                    __('Add the others by name, and choose the person who looks after each one.'),
                    __('Open a room to see what is in it. "Print the room list" gives a page to sign and hang behind the door.'),
                ],
                'tip' => __('The person who looks after a room answers for everything in it, unless an item has its own person.'),
            ],
            'add' => [
                'title' => __('Add what the school owns'),
                'asks' => __('We bought 30 laptops.'),
                'rights' => $manage, 'to' => 'admin.equipment.items.create', 'icon' => 'fa-plus',
                'steps' => [
                    __('Say what it is and how many there are. For 30 laptops alike, write 30 once.'),
                    __('Leave the code empty: each item gets the next free one, such as LAP-001 to LAP-030.'),
                    __('Choose the room. Tick "Can be lent" only for things people sign out, like laptops and projectors, not chairs.'),
                    __('Press "Add". The new items are shown, ready for you to print their stickers.'),
                ],
                'tip' => __('The cost you write is only a note. It does not record a payment.'),
            ],
            'import' => [
                'title' => __('Bring in a list from Excel'),
                'asks' => __('We already have our inventory in a file.'),
                'rights' => $manage, 'to' => 'admin.equipment.import', 'icon' => 'fa-file-excel',
                'steps' => [
                    __('Download the empty file. Its second page explains every column.'),
                    __('Put one kind of item on each row. Only the first column must be filled.'),
                    __('Choose the file and press "Check the file". Nothing is saved yet: you see what will be added and what has to be corrected.'),
                    __('When the list is right, press "Add these items". Everything is added together, or nothing is.'),
                ],
                'tip' => __('A room in the file that is not in the system yet is added for you.'),
            ],
            'stickers' => [
                'title' => __('Print stickers'),
                'asks' => __('How do we mark our things?'),
                'rights' => $manage, 'to' => 'admin.equipment.items.index', 'icon' => 'fa-qrcode',
                'steps' => [
                    __('In the Property list, tick the items. To take a whole room, choose the room first, then tick the box at the top.'),
                    __('Press "Print stickers", and print on A4 label paper.'),
                    __('Cut along the lines and stick each one where it can be scanned, not on a part that comes off.'),
                ],
                'tip' => __('Sticker lost? Tick the item and print it again. The code stays the same.'),
            ],
            'move' => [
                'title' => __('Move items to another room or person'),
                'asks' => __('Five laptops go from the computer lab to the library.'),
                'rights' => $manage, 'to' => 'admin.equipment.items.index', 'icon' => 'fa-exchange-alt',
                'steps' => [
                    __('Tick the items in the Property list and press "Move".'),
                    __('Choose the new room, the new person responsible, or both.'),
                    __('Check the list, then press "Move them". The old and the new room stay in each item\'s history.'),
                ],
                'tip' => __('This is for a lasting change. For a few hours or days, lend the item at the desk instead.'),
            ],
            'lend' => [
                'title' => __('Lend an item and take it back'),
                'asks' => __('A student needs a projector for class.'),
                'rights' => $desk, 'to' => 'admin.equipment.desk', 'icon' => 'fa-hand-holding',
                'steps' => [
                    __('Open Lend and take back. Scan the person\'s ID card, then the item\'s sticker. You can also type the numbers.'),
                    __('Say what it is for and when it is due back, then press "Lend".'),
                    __('When it comes back, scan the sticker again, scan the card of whoever brought it, tick what came with it, and say if it is fine, damaged or missing something.'),
                ],
                'tip' => __('Someone with a late item cannot borrow another. A student can borrow only items marked for students.'),
            ],
            'late' => [
                'title' => __('See what is out, late, damaged or lost'),
                'asks' => __('Who still has our things?'),
                'rights' => $all, 'to' => 'admin.equipment.board', 'icon' => 'fa-clock',
                'steps' => [
                    __('Open Out right now. The latest ones are at the top.'),
                    __('Press a person\'s name to see everything they borrowed before.'),
                    __('If an item is not coming back, mark it lost and say what happened. It stays on the borrower\'s record.'),
                    __('Items that came back damaged wait under "To follow up" until you say how it was settled.'),
                ],
                'tip' => __('The system reminds the borrower by itself, in their Mailbox and by email.'),
            ],
            'repair' => [
                'title' => __('Send an item for repair'),
                'asks' => __('A microscope is broken.'),
                'rights' => $manage, 'to' => 'admin.equipment.repairs.index', 'icon' => 'fa-tools',
                'steps' => [
                    __('Open Repairs and press "Send for repair". Choose the item and say what is wrong.'),
                    __('Write who is repairing it and when you expect it. Until then nobody can borrow it.'),
                    __('When it is over, press "It is back": say whether it was fixed, and what it cost.'),
                ],
                'tip' => __('The repair cost is only a note. Enter the payment under Expenses as usual.'),
            ],
            'accounts' => [
                'title' => __('Put items in the asset register'),
                'asks' => __('The accountant needs their value in the books.'),
                'rights' => $manage, 'also' => 'fixed-asset-create', 'to' => 'admin.equipment.items.index', 'icon' => 'fa-calculator',
                'steps' => [
                    __('Tick the items and press "Asset register". Items bought together can share one entry.'),
                    __('The form opens already filled with the name, the date, the cost and the room.'),
                    __('Choose the category, check how many years it will last, and save.'),
                ],
                'tip' => __('If the purchase was already entered as an expense, ask the accountant first, or its cost would count twice.'),
            ],
            'desks' => [
                'title' => __('Decide who lends, and the lending hours'),
                'asks' => __('The nursing lab lends its own items.'),
                'rights' => $manage, 'to' => 'admin.equipment.settings', 'icon' => 'fa-cog',
                'steps' => [
                    __('Open Desk settings and add a desk for each office or lab that lends, for example "Nursing lab".'),
                    __('On each item, choose the desk under "Lent from". The sticker then says where to return it.'),
                    __('Set the time items are due back, and when reminders go out.'),
                ],
                'tip' => __('Who may lend and who may manage is decided in Roles, under "Stores and property".'),
            ],
        ];
    }

    /** The topics this person can really use. */
    public static function topicsFor(?User $user): array
    {
        return array_filter(self::topics(), fn ($t) => $user && $user->canAny($t['rights']) && (empty($t['also']) || $user->can($t['also'])));
    }
}
