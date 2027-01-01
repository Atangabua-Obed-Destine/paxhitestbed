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
        $store = ['supply-store'];
        $see = ['supply-view', 'supply-store', 'supply-approve'];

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
            'supplies' => [
                'title' => __('See what is left in the store'),
                'asks' => __('Do we still have paper? What is about to expire?'),
                'rights' => $see, 'to' => 'admin.equipment.supplies.index', 'icon' => 'fa-box-open',
                'steps' => [
                    __('Open Supplies. Each line says how many are left and in which room.'),
                    __('Press one of the boxes at the top to see only what is nearly finished, expiring or expired.'),
                    __('Press the name of a supply to see who received it, when, and who gave it.'),
                ],
                'tip' => __('Supplies are things that are used up, like paper and gloves. Laptops and chairs are in the Property list.'),
            ],
            'supply-ask' => [
                'title' => __('Ask for supplies'),
                'asks' => __('My class needs 40 pairs of gloves on Monday.'),
                'rights' => ['supply-request', 'supply-store', 'supply-approve'], 'to' => 'admin.equipment.supplies.requests.create', 'icon' => 'fa-clipboard-list',
                'steps' => [
                    __('Choose what you need and how many. Add a line for each thing.'),
                    __('Say what it is for, for which department, and the day you need it. Then press "Send the request".'),
                    __('When it is approved, the button at the bottom of your screen tells you. Go and collect it at the store.'),
                ],
                'tip' => __('You can cancel your request as long as nothing was given.'),
            ],
            'supply-approve' => [
                'title' => __('Answer a request for supplies'),
                'asks' => __('Who agrees before the store gives?'),
                'rights' => ['supply-approve'], 'to' => 'admin.equipment.supplies.requests.index', 'icon' => 'fa-check-circle',
                'steps' => [
                    __('Open Requests and press the number of one that is waiting. You see beside each line how many the store has.'),
                    __('To allow less, change the number. Write 0 to leave a line out.'),
                    __('Press "Approve", or write why and press "Refuse". The person sees your answer.'),
                ],
                'tip' => __('Nobody approves their own request or their own count: somebody else does.'),
            ],
            'supply-give' => [
                'title' => __('Give out supplies'),
                'asks' => __('Somebody is at the store with an approved request, or needs chalk now.'),
                'rights' => $store, 'to' => 'admin.equipment.supplies.give', 'icon' => 'fa-hand-holding',
                'steps' => [
                    __('For an approved request: open Requests, press its number, choose the room, check the numbers and press "Give out". You can give a part now and the rest later.'),
                    __('Without a request: open Give out, choose the room, and say if it is for a department, a member of staff or a student. For a student, scan the ID card.'),
                    __('Write what you give and how many, then press "Give out". You can print the paper for a signature.'),
                ],
                'tip' => __('What expires first is taken first. Brought back unused? Open the history and press "Brought back" on that line.'),
            ],
            'supply-receive' => [
                'title' => __('Receive a delivery'),
                'asks' => __('The supplier brought 50 reams of paper.'),
                'rights' => $store, 'to' => 'admin.equipment.supplies.deliveries.create', 'icon' => 'fa-truck',
                'steps' => [
                    __('Count what came. Choose the room, the supplier and the day.'),
                    __('Write each supply, how many, the price of one, and the expiry date if there is one. Then press "Put it in stock".'),
                    __('The accountant can then press "Prepare the bill" on the delivery. It makes a draft bill, to be checked and approved under Supplier bills.'),
                ],
                'tip' => __('Paid on the spot in a shop? Enter the payment under Expenses as usual, and prepare no bill, or it counts twice.'),
            ],
            'supply-add' => [
                'title' => __('Add a supply to the list'),
                'asks' => __('We now also use printer ink.'),
                'rights' => $store, 'to' => 'admin.equipment.supplies.create', 'icon' => 'fa-plus',
                'steps' => [
                    __('Write its name and how it is counted, for example "ream" or "litre".'),
                    __('Write at how many the system should warn you that it is nearly finished.'),
                    __('If some are already on the shelf, write how many and in which room. For a new purchase leave it empty and use "Receive a delivery".'),
                ],
                'tip' => __('Tick "It has an expiry date" for reagents, medicines and food. The system then asks for the date each time.'),
            ],
            'supply-import' => [
                'title' => __('Bring in a list of supplies from Excel'),
                'asks' => __('The store keeper already has a list.'),
                'rights' => $store, 'to' => 'admin.equipment.supplies.import', 'icon' => 'fa-file-excel',
                'steps' => [
                    __('Download the empty file. Its second page explains every column.'),
                    __('Write one supply on each row, with how many are there today and in which room.'),
                    __('Choose the file and press "Check the file". Nothing is saved yet: you see what will be added and what to correct.'),
                    __('When it is right, press "Add this list". Everything is added together, or nothing is.'),
                ],
                'tip' => __('It is for the first list. Later purchases go through "Receive a delivery".'),
            ],
            'supply-move' => [
                'title' => __('Move supplies to another room'),
                'asks' => __('The nursing lab keeps its own gloves.'),
                'rights' => $store, 'to' => 'admin.equipment.supplies.move', 'icon' => 'fa-exchange-alt',
                'steps' => [
                    __('Choose the room they leave and the room they go to.'),
                    __('Write what and how many, then press "Move them".'),
                    __('Both rooms are changed at the same time, and the history shows it.'),
                ],
                'tip' => __('Use this when the school still has them. When they are for using up, give them out instead.'),
            ],
            'supply-count' => [
                'title' => __('Count the stock'),
                'asks' => __('Is what the system says really on the shelf?'),
                'rights' => ['supply-store', 'supply-approve'], 'to' => 'admin.equipment.supplies.counts.index', 'icon' => 'fa-tasks',
                'steps' => [
                    __('Choose the room and press "Start counting". Print the list if you want to walk with it.'),
                    __('Write how many you really see on each line, and 0 where there is none. The page does not tell you what the system has, so the count is honest.'),
                    __('Press "Finished: hand it in". You can also save and go on later.'),
                    __('Somebody else sees what differs, and approves or refuses. Only then is the stock corrected.'),
                ],
                'tip' => __('Something expired or spoilt? Open that supply: a person who approves can press "Throw away" and say why.'),
            ],
            'supply-history' => [
                'title' => __('See everything that came in and went out'),
                'asks' => __('How much paper did the administration use this term?'),
                'rights' => $see, 'to' => 'admin.equipment.supplies.history', 'icon' => 'fa-history',
                'steps' => [
                    __('Open Supplies history. The newest line is at the top.'),
                    __('Choose a supply, a department, a room or two dates, then press "Show".'),
                    __('"Excel file" saves the same lines, to add up or to print.'),
                ],
                'tip' => __('A line is never changed. A mistake is put right with a new line, so everybody can see it.'),
            ],
            'shop-sell' => [
                'title' => __('Sell something at the school shop'),
                'asks' => __('A student wants a T-shirt and a magazine.'),
                'rights' => ['shop-sell'], 'to' => 'admin.equipment.shop.sell', 'icon' => 'fa-cash-register',
                'steps' => [
                    __('Press the items, or their size. The number beside a size is how many are left.'),
                    __('Scan the buyer\'s card, or type the matricule or the name. For a visitor, choose "Somebody who is not in the system".'),
                    __('Choose cash or mobile money. For cash, type what the buyer gives you: the change is worked out. For mobile money, type the transaction number.'),
                    __('Press "Take the payment", check the list with the buyer, then press "Yes, print the receipt".'),
                ],
                'tip' => __('If the person has to pay for something lost or damaged, it appears in red. Press "Add" to put it on the same receipt.'),
            ],
            'shop-till' => [
                'title' => __('Open and close your till'),
                'asks' => __('It is the end of the day. What do I do with the money?'),
                'rights' => ['shop-sell'], 'to' => 'admin.equipment.shop.tills.index', 'icon' => 'fa-lock',
                'steps' => [
                    __('Before the first sale, open your till: choose the room you sell from, and write the change already in the drawer.'),
                    __('At the end, press "Close the till" and write how many notes and coins of each there are, with the change you started with.'),
                    __('You then see if the count is right, and how much to hand over.'),
                    __('Give the money to the accountant. It stays under your name until they confirm it.'),
                ],
                'tip' => __('Close the till every day. The next day you cannot sell before the old one is closed.'),
            ],
            'shop-back' => [
                'title' => __('Take something back, or change a size'),
                'asks' => __('The T-shirt is too small.'),
                'rights' => ['shop-sell'], 'to' => 'admin.equipment.shop.sales.index', 'icon' => 'fa-undo',
                'steps' => [
                    __('Find the receipt by its number or the buyer\'s name, and open it.'),
                    __('Press "Take it back" beside the item. Choose another size, or give the money back.'),
                    __('Say if the item is as new. Only then does it go back in the stock.'),
                    __('Write why, and save. For money back, take it out of your drawer and give it to the buyer.'),
                ],
                'tip' => __('Your till must be open. An old sale can only be taken back by the person who manages the shop.'),
            ],
            'shop-events' => [
                'title' => __('Give items out to sell at a ceremony'),
                'asks' => __('Students will sell T-shirts and magazines at the graduation.'),
                'rights' => ['shop-sell', 'shop-manage'], 'to' => 'admin.equipment.shop.given.index', 'icon' => 'fa-hand-holding',
                'steps' => [
                    __('Press "Give items out". Choose the room, and write how many of each item the person takes.'),
                    __('Scan their card or type their name. For somebody who is not in the system, write the full name and phone number.'),
                    __('Choose the event, and the day they have to bring back the money and the rest.'),
                    __('Count the items together, print the sheet, and both sign it. They now sell without using the system.'),
                ],
                'tip' => __('One sheet for each person. If somebody comes for more, make a second sheet. Nothing enters the accounts yet.'),
            ],
            'shop-events-back' => [
                'title' => __('After the ceremony: count back and take the money'),
                'asks' => __('Mary comes back with 8 T-shirts and some money.'),
                'rights' => ['shop-sell', 'shop-manage'], 'to' => 'admin.equipment.shop.given.index', 'icon' => 'fa-clipboard-check',
                'steps' => [
                    __('Open the sheet of the person. Count the items with them and write what came back. It returns to the stock.'),
                    __('Tick "That is everything". The system takes the rest as sold and shows how much money they have to hand in.'),
                    __('With your till open, write what they really hand in, and print the receipt for them. It can be a part: the rest stays under their name.'),
                    __('Close your till as usual. The money enters the accounts when the accountant receives it.'),
                ],
                'tip' => __('Damaged, lost and free items, and money that will never be paid, are decided by the person who manages the shop, with a reason.'),
            ],
            'shop-events-result' => [
                'title' => __('See the result of an event'),
                'asks' => __('How much did we sell at the graduation, and who still owes?'),
                'rights' => ['shop-sell', 'shop-manage', 'shop-cash'], 'to' => 'admin.equipment.shop.given.index', 'icon' => 'fa-chart-pie',
                'steps' => [
                    __('Under "Items given out to sell", press the name of the event.'),
                    __('The boxes show what was sold, what was handed in at the shop, and how much of it is already in the accounts.'),
                    __('Below, see each person and what they still have to account for, then each item.'),
                ],
                'tip' => __('The Excel file has both lists, for the report of the event.'),
            ],
            'shop-items' => [
                'title' => __('Add items to sell and set the prices'),
                'asks' => __('We have new T-shirts in five sizes.'),
                'rights' => ['shop-manage'], 'to' => 'admin.equipment.shop.items.index', 'icon' => 'fa-tshirt',
                'steps' => [
                    __('Press "Add an item to sell" and write its name.'),
                    __('Write one line for each size, with its price. An item without sizes has one line with the size left empty.'),
                    __('Write how many there are today, and in which room. The seller sells from that room.'),
                    __('When more arrive, the store keeper uses "Receive a delivery", as for other supplies. To carry some to the shop, use "Move".'),
                ],
                'tip' => __('A new price counts from the next sale. Old receipts keep the old price.'),
            ],
            'shop-money' => [
                'title' => __('Receive the money of a till'),
                'asks' => __('The seller brings me the money of the day.'),
                'rights' => ['shop-cash'], 'to' => 'admin.equipment.shop.tills.index', 'icon' => 'fa-hand-holding-usd',
                'steps' => [
                    __('Open the closed till. You see how much there is to hand over in cash and in mobile money.'),
                    __('Count the cash with the seller, and check the mobile money on the phone or the statement. Write what you really received.'),
                    __('Press "Check". You see what goes into the accounts, and if something is missing.'),
                    __('Press "Yes, I have this money". It is recorded as income at that moment, once. Do not type it again under Incomes.'),
                ],
                'tip' => __('Nobody can receive their own till. A mistake is corrected on the till, with "Cancel the receipt of this money".'),
            ],
            'shop-report' => [
                'title' => __('See what the shop sold'),
                'asks' => __('Which size sells best? Did we gain on the magazine?'),
                'rights' => ['shop-manage', 'shop-cash'], 'to' => 'admin.equipment.shop.report', 'icon' => 'fa-chart-bar',
                'steps' => [
                    __('Choose two dates and press "Show". The item that brought the most money is at the top.'),
                    __('"More than it cost" compares with the last price the school paid, when the delivery was written with its price.'),
                    __('For each receipt, open Shop sales. Both pages can be saved as an Excel file.'),
                ],
                'tip' => __('"More than it cost" is a guide, not the profit in the accounts.'),
            ],
            'shop-settings' => [
                'title' => __('Prepare the shop'),
                'asks' => __('Where does the shop\'s money go in the accounts?'),
                'rights' => ['shop-manage', 'shop-cash'], 'to' => 'admin.equipment.shop.settings', 'icon' => 'fa-sliders-h',
                'steps' => [
                    __('The accountant chooses the income category for the shop. Until then you can sell, but the money cannot be received.'),
                    __('Say for how many days a seller may take things back.'),
                    __('Write a line for the bottom of the receipt, if you want one.'),
                ],
                'tip' => __('This is done once. Changing it later does not touch money already received.'),
            ],
            'shop-charge' => [
                'title' => __('Make somebody pay for a lost or damaged item'),
                'asks' => __('A student lost a calculator.'),
                'rights' => ['equipment-desk'], 'to' => 'admin.equipment.board', 'icon' => 'fa-exclamation-circle',
                'steps' => [
                    __('Mark the item lost in Out right now, or take it back as damaged.'),
                    __('On the same page press "Ask for payment" and write the amount.'),
                    __('The person pays at the school shop. The seller sees the amount as soon as the person is chosen.'),
                    __('Once it is paid, the line leaves the list by itself, and the receipt number stays on the loan.'),
                ],
                'tip' => __('If it does not have to be paid, press "Nothing to pay" and say why.'),
            ],
            'room-check' => [
                'title' => __('Check a room once a year'),
                'asks' => __('Is everything that should be in the computer lab still there?'),
                'rights' => $all, 'to' => 'admin.equipment.checks.index', 'icon' => 'fa-clipboard-check',
                'steps' => [
                    __('Under "Check the rooms", press "Check" beside the room. Go there with a phone, or with the handheld scanner.'),
                    __('Scan the sticker of everything you see. Each item turns green. If a sticker does not scan, find the item on the list and press "I see it".'),
                    __('If something is from another room, scan it too: it is shown apart. Write the condition beside an item when it has changed.'),
                    __('When you have looked everywhere, press "Finished: hand it in". What is lent out or in repair is not counted as missing.'),
                ],
                'tip' => __('Every scan is saved at once, so you can stop and go on tomorrow, or two people can scan together. Nothing changes in the property list until somebody else approves the check.'),
            ],
            'room-check-approve' => [
                'title' => __('Approve a room check'),
                'asks' => __('The lab was checked and two laptops are missing. What now?'),
                'rights' => $manage, 'to' => 'admin.equipment.checks.index', 'icon' => 'fa-check-double',
                'steps' => [
                    __('Open the check that waits for approval. Missing items come first, then items that belong to another room.'),
                    __('For each missing item, choose "Go on looking for it" or "Mark as lost".'),
                    __('For each item from another room, choose whether it goes back or stays in this room from now on.'),
                    __('Press "Approve". The property list changes at once, and each item keeps the change in its history.'),
                ],
                'tip' => __('You cannot approve a check you made yourself. If it was done badly, refuse it and say why: nothing changes.'),
            ],
            'clearance' => [
                'title' => __('Clear somebody who leaves'),
                'asks' => __('Mary has finished her studies and comes for her papers.'),
                'rights' => ['clearance-view', 'clearance-give', 'clearance-manage'], 'to' => 'admin.equipment.clearance.index', 'icon' => 'fa-user-check',
                'steps' => [
                    __('Scan the ID card, or type the matricule, the staff number or the name.'),
                    __('The list shows all they still have: borrowed items, library books, items to sell, money to pay, hostel room and school fees. For staff also rooms and items they answer for, and salary advances.'),
                    __('Send them to settle each line. A line goes away by itself when it is settled there.'),
                    __('When nothing is left, press "Check and give", print the paper, sign it and stamp it.'),
                ],
                'tip' => __('The person who manages clearances can let somebody go with things still open. The reason and the list are then on the paper.'),
            ],
            'reports' => [
                'title' => __('See the property reports'),
                'asks' => __('What does the school own, what did we lose, and which department uses the most paper?'),
                'rights' => [...$all, ...$see], 'to' => 'admin.equipment.reports', 'icon' => 'fa-chart-bar',
                'steps' => [
                    __('Choose a report at the top: what the school has, what was lost, repaired and lent, or the supplies used.'),
                    __('For the last two, choose the days and press "Show".'),
                    __('Press "Excel file" beside a table to keep it, or "Print" for the whole page.'),
                ],
                'tip' => __('You see the reports of the parts you work with. What things cost is shown only to those who manage them.'),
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
